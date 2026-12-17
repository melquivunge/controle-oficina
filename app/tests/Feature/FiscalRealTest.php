<?php

namespace Tests\Feature;

use App\Enums\Papel;
use App\Integracoes\Fiscal\NfeSefaz;
use App\Integracoes\Fiscal\NfseNacional;
use App\Jobs\ProcessarDocumentoFiscal;
use App\Models\AuditEvent;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\FiscalDocument;
use App\Models\Ordem;
use App\Models\Unidade;
use App\Services\Entradas;
use App\Services\Fiscal;
use App\Services\Orcamentos;
use App\Services\Ordens;
use App\Support\DadosFiscais;
use App\Support\Danfse;
use App\Support\Municipios;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use NFePHP\Common\Signer;
use NFePHP\NFe\Tools;
use Tests\TestCase;

/**
 * Etapa 2 fiscal (09/11/2026): certificado A1 e emissão real (NFS-e Sefin Nacional, NF-e SEFAZ) com a Fazenda simulada
 * por Http::fake. Certificado de teste fictício (tests/fixtures, CNPJ de teste 11.222.333/0001-81, senha "senha-teste").
 * A comunicação real com a Fazenda é verificada à parte, em homologação, com o certificado da empresa.
 */
class FiscalRealTest extends TestCase
{
    private const CNPJ = '11222333000181';

    private Unidade $unidade;

    private array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Empresa::create(['razao_social' => 'Oficina Teste Ltda', 'nome_fantasia' => 'Oficina Teste', 'cnpj' => self::CNPJ, 'telefone' => '6133334444',
            'email' => 'contato@oficina.test', 'cep' => '70040010', 'logradouro' => 'Rua das Rodas', 'numero' => '17', 'bairro' => 'Asa Sul', 'cidade' => 'Brasília', 'uf' => 'DF']);
        $this->unidade = Unidade::factory()->create();
    }

    private function pfx(string $nome = 'certificado-teste.pfx'): UploadedFile
    {
        return new UploadedFile(base_path('tests/fixtures/'.$nome), $nome, 'application/x-pkcs12', null, true);
    }

    private function guardarCertificado(): void
    {
        $this->entrarComo($this->usuario(Papel::Proprietario))->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'senha-teste'])
            ->assertSessionHasNoErrors();
    }

    private function aprovada(array $itens = [['descricao' => 'Alinhamento', 'quantidade' => '1', 'preco' => '350']]): Ordem
    {
        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        $ger = $this->usuario(Papel::Gerente, $this->unidade);
        $o = app(Entradas::class)->registrar($rec, ['unidade_id' => $this->unidade->id, 'nome' => 'Mariana Costa', 'telefone' => '61991234567', 'placa' => 'ABC1D23', 'motivo' => 'x']);
        DB::table('clientes')->where('id', $o->cliente_id)->update(['documento' => '52998224725']);
        app(Ordens::class)->iniciarDiagnostico($o, $this->usuario(Papel::Mecanico, $this->unidade));
        $v = app(Orcamentos::class)->salvarRascunho($o, $ger, $itens);
        app(Orcamentos::class)->aprovarDireto($v, $ger);

        return $o->fresh();
    }

    private function sefinAutoriza(): void
    {
        Http::fake(function (Request $r) {
            $this->enviados[] = $r;
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/nfse')) {
                $dps = gzdecode(base64_decode($r['dpsXmlGZipB64']));
                preg_match('/<nDPS>(\d+)</', $dps, $n);

                return Http::response(['chaveAcesso' => '53001082'.self::CNPJ.str_pad($n[1], 28, '0', STR_PAD_LEFT),
                    'nfseXmlGZipB64' => base64_encode(gzencode('<NFSe><infNFSe><nNFSe>'.(100 + (int) $n[1]).'</nNFSe></infNFSe>'.$dps.'</NFSe>'))], 201);
            }
            if (str_contains($r->url(), '/danfse/')) {
                return Http::response('%PDF-1.4 teste', 200, ['Content-Type' => 'application/pdf']);
            }
            if (str_contains($r->url(), '/eventos')) {
                return Http::response(['eventoXmlGZipB64' => base64_encode(gzencode('<evento/>'))], 201);
            }
            if (str_contains($r->url(), '/dps/')) {
                return Http::response('', 404);
            }

            return Http::response(['erro' => 'inesperado'], 500);
        });
    }

    // ---------- Certificado ----------

    public function test_certificado_e_guardado_criptografado_e_so_quem_configura_envia(): void
    {
        $ger = $this->usuario(Papel::Gerente, $this->unidade);
        $this->entrarComo($ger)->get(route('certificado.edit'))->assertForbidden();
        $this->entrarComo($ger)->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'senha-teste'])->assertForbidden();

        $dono = $this->usuario(Papel::Proprietario);
        $this->entrarComo($dono)->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'errada'])->assertSessionHasErrors('certificado');
        $this->assertSame(0, CertificadoDigital::count());

        $this->entrarComo($dono)->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'senha-teste'])->assertSessionHasNoErrors();
        $c = CertificadoDigital::sole();
        $this->assertSame([self::CNPJ, 'OFICINA TESTE LTDA'], [$c->documento, $c->titular]);
        $bruto = DB::table('certificados_digitais')->first();
        $this->assertStringNotContainsString('senha-teste', $bruto->senha, 'senha cifrada no banco');
        $this->assertStringNotContainsString(substr(base64_encode(file_get_contents(base_path('tests/fixtures/certificado-teste.pfx'))), 0, 40), $bruto->pfx);
        $this->assertSame(self::CNPJ, $c->certificado()->getCnpj(), 'abre de novo a partir do banco');

        $this->entrarComo($dono)->get(route('certificado.edit'))->assertOk()->assertSee('11.222.333/0001-81')->assertDontSee('senha-teste');
        $this->assertTrue(AuditEvent::where('acao', 'certificado_enviado')->exists());

        // Formato antigo (RC2) também abre: provedor legacy do OpenSSL ligado na imagem.
        $this->entrarComo($dono)->post(route('certificado.store'), ['certificado' => $this->pfx('certificado-teste-legado.pfx'), 'senha' => 'senha-teste'])->assertSessionHasNoErrors();
        $this->assertSame(1, CertificadoDigital::count(), 'só o atual fica guardado');
    }

    public function test_senha_do_certificado_nao_fica_na_sessao_apos_erro(): void
    {
        $this->entrarComo($this->usuario(Papel::Proprietario))->from(route('certificado.edit'))
            ->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'senha-que-vazaria'])->assertSessionHasErrors('certificado');
        $this->assertStringNotContainsString('senha-que-vazaria', serialize(session()->all()));
    }

    public function test_certificado_de_outro_cnpj_e_recusado(): void
    {
        Empresa::atual()->update(['cnpj' => '11444777000161']);
        $this->entrarComo($this->usuario(Papel::Proprietario))->post(route('certificado.store'), ['certificado' => $this->pfx(), 'senha' => 'senha-teste'])
            ->assertSessionHasErrors(['certificado' => 'Este certificado é do CNPJ 11.222.333/0001-81, mas a empresa cadastrada está com o CNPJ 11.444.777/0001-61. Corrija em Identidade da empresa ou envie o certificado certo.']);
        $this->assertSame(0, CertificadoDigital::count());
    }

    public function test_banco_demo_nunca_liga_a_emissao_real(): void
    {
        $ler = function (string $banco) {
            $_ENV['OFICINA_FISCAL'] = $_SERVER['OFICINA_FISCAL'] = 'producao';
            $_ENV['OFICINA_BANCO'] = $_SERVER['OFICINA_BANCO'] = $banco;
            try {
                return (require config_path('oficina.php'))['fiscal']['modo'];
            } finally {
                unset($_ENV['OFICINA_FISCAL'], $_SERVER['OFICINA_FISCAL'], $_ENV['OFICINA_BANCO'], $_SERVER['OFICINA_BANCO']);
            }
        };
        $this->assertSame('producao', $ler('principal'));
        $this->assertNull($ler('demo'));
    }

    // ---------- NFS-e Nacional ----------

    public function test_nfse_homologacao_assina_envia_e_guarda_pdf_xml_e_chave(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        $this->sefinAutoriza();
        $o = $this->aprovada();
        $o->forceFill(['chassi' => 'VP918595'])->save(); // chassi da OS sem placa vai na descrição (17/12/2026)
        app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade), observacao: "Garantia de 90 dias\x07"); // fila síncrona nos testes

        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame('Garantia de 90 dias', $d->observacao, 'caractere de controle removido');
        $this->assertSame(['autorizado', 2, '3', 1, '101', 'homologacao'], [$d->status, $d->ambiente, $d->serie, (int) $d->numero_dps, $d->numero, $d->provedor]);
        $this->assertSame(50, strlen($d->chave_acesso));
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($d->arquivo));
        $this->assertStringContainsString('<nNFSe>101</nNFSe>', Storage::disk('local')->get($d->xml));

        $post = collect($this->enviados)->first(fn ($r) => $r->method() === 'POST');
        $this->assertSame('https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse', $post->url());
        $dps = gzdecode(base64_decode($post['dpsXmlGZipB64']));
        $this->assertTrue(Signer::isSigned($dps, 'infDPS'), 'assinatura XMLDSig válida');
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $dps, 'E1229 da Sefin sem a declaração');
        $this->assertStringContainsString('rsa-sha256', $dps);
        $id = NfseNacional::idDps('5300108', self::CNPJ, '3', 1);
        $this->assertSame(45, strlen($id));
        $this->assertStringContainsString('Id="'.$id.'"', $dps);
        foreach (['<tpAmb>2</tpAmb>', '<serie>3</serie>', '<nDPS>1</nDPS>', '<CPF>52998224725</CPF>', '<xNome>Mariana Costa</xNome>', '<opSimpNac>3</opSimpNac>',
            '<cTribNac>140101</cTribNac>', '<vServ>350.00</vServ>', '<vTotTribMun>7.00</vTotTribMun>', '<xDescServ>OS '.$o->numero.' - Chassi VP918595 - 1 x Alinhamento. Obs.: Garantia de 90 dias</xDescServ>'] as $t) {
            $this->assertStringContainsString($t, $dps);
        }

        // A segunda ordem pega o número seguinte.
        $o2 = $this->aprovada();
        app(Fiscal::class)->solicitar($o2, $this->usuario(Papel::Recepcao, $this->unidade));
        $this->assertSame(2, (int) FiscalDocument::where('ordem_id', $o2->id)->value('numero_dps'));

        // Tela da OS: chave, aviso de homologação e XML; download do PDF e do XML.
        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        $this->entrarComo($rec)->get("/ordens/{$o->numero}?aba=documentos")->assertSee($d->chave_acesso)->assertSee('Homologação: sem validade fiscal.')->assertSee('Baixar XML');
        $this->entrarComo($rec)->get(route('fiscal.baixar', [$o, $d]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->entrarComo($rec)->get(route('fiscal.baixar', [$o, $d, 'xml' => 1]))->assertOk()->assertHeader('Content-Type', 'application/xml');
    }

    public function test_nfse_rejeitada_mostra_motivo_e_nova_tentativa_reaproveita_o_numero(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake(['*/dps/*' => Http::response('', 404), '*/nfse' => Http::response(['erros' => [['Codigo' => 'E0312', 'Descricao' => 'Código de tributação inválido']]], 400)]);
        $o = $this->aprovada();
        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        app(Fiscal::class)->solicitar($o, $rec);
        $r = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame(['rejeitado', 'E0312 Código de tributação inválido', 1], [$r->status, $r->mensagem, (int) $r->numero_dps]);

        Http::swap(new Factory); // troca a Fazenda simulada
        Http::preventStrayRequests();
        $this->sefinAutoriza();
        $novo = app(Fiscal::class)->reprocessar($r, $rec)->fresh();
        $this->assertSame(['autorizado', 1], [$novo->status, (int) $novo->numero_dps], 'rejeitada não consome número');
        $this->assertNull($r->fresh()->numero_dps);
    }

    public function test_nfse_fora_do_ar_fica_pendente_e_repete_o_mesmo_numero(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake(['*/dps/*' => Http::response('', 404), '*/nfse' => Http::response('Service Unavailable', 503)]);
        $o = $this->aprovada();
        try {
            app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        } catch (\RuntimeException) {
        }
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame(['pendente', 1], [$d->status, (int) $d->numero_dps]);
        $this->assertStringContainsString('indisponível', $d->mensagem);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->sefinAutoriza();
        (new ProcessarDocumentoFiscal($d->id))->handle(app(Fiscal::class));
        $this->assertSame(['autorizado', 1], [$d->fresh()->status, (int) $d->fresh()->numero_dps]);
        $this->assertTrue(collect($this->enviados)->contains(fn ($r) => str_contains($r->url(), '/dps/'.NfseNacional::idDps('5300108', self::CNPJ, '3', 1))), 'consulta a DPS antes de reenviar');
    }

    public function test_producao_respeita_proximo_numero_aumentado_e_denegada_nao_devolve_numero(): void
    {
        $doc = fn (Ordem $o, string $status, ?int $n, ?string $msg) => FiscalDocument::create(['ordem_id' => $o->id, 'unidade_id' => $o->unidade_id, 'orcamento_id' => $o->orcamentoAprovado->id,
            'tipo' => 'nfe', 'valor_centavos' => 100, 'status' => $status, 'provedor' => 'producao', 'solicitado_por' => $this->usuario(Papel::Recepcao, $this->unidade)->id,
            'chave_idempotencia' => bin2hex(random_bytes(16)), 'ambiente' => 1, 'serie' => '1', 'numero_dps' => $n, 'mensagem' => $msg]);
        $numerar = fn (FiscalDocument $d, array $f) => (int) (new \ReflectionMethod(Fiscal::class, 'numerar'))->invoke(app(Fiscal::class), $d, 1, $f)->numero_dps;
        $f = ['nfe_serie' => '1', 'nfse_serie' => '3', 'nfe_proximo_numero' => '20', 'nfse_proximo_numero' => ''];
        $o = $this->aprovada();
        $this->assertSame(20, $numerar($doc($o, 'pendente', null, null), $f));
        $this->assertSame(21, $numerar($doc($this->aprovada(), 'pendente', null, null), $f));
        $this->assertSame(50, $numerar($doc($this->aprovada(), 'pendente', null, null), ['nfe_proximo_numero' => '50'] + $f), 'aumentar o próximo número vale');

        $o2 = $this->aprovada();
        $doc($o2, 'rejeitado', 49, '301 Uso denegado');
        $this->assertSame(51, $numerar($doc($this->aprovada(), 'pendente', null, null), ['nfe_proximo_numero' => '1'] + $f));
        $this->assertSame(52, $numerar($doc($o2, 'pendente', null, null), ['nfe_proximo_numero' => '1'] + $f), 'denegada mantém o número; a nova tentativa pega outro');
    }

    public function test_certificado_corrompido_nao_expoe_a_senha(): void
    {
        $this->guardarCertificado();
        $c = CertificadoDigital::sole();
        $c->pfx = base64_encode('lixo');
        try {
            $c->certificado();
            $this->fail('deveria falhar');
        } catch (\RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('senha-teste', $e->getTraceAsString().$e->getMessage());
        }
    }

    private function pendenteNaSefin(): array
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake(['*/dps/*' => Http::response('', 404), '*/nfse' => Http::response('Service Unavailable', 503)]);
        $o = $this->aprovada();
        try {
            app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        } catch (\RuntimeException) {
        }

        return [$o, FiscalDocument::where('ordem_id', $o->id)->sole()];
    }

    public function test_parar_emissao_encerra_as_tentativas_e_devolve_o_numero(): void
    {
        [$o, $d] = $this->pendenteNaSefin();
        $outra = $this->usuario(Papel::Recepcao, Unidade::factory()->create());
        $this->entrarComo($outra)->post(route('fiscal.interromper', [$o, $d]))->assertForbidden();
        $this->assertSame('pendente', $d->fresh()->status);

        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        $this->entrarComo($rec)->get("/ordens/{$o->numero}?aba=documentos")->assertSee('Parar emissão');
        $this->entrarComo($rec)->post(route('fiscal.interromper', [$o, $d]))->assertSessionHas('sucesso', 'Emissão interrompida. O sistema parou de tentar.');
        $this->assertSame('rejeitado', $d->fresh()->status);
        $this->assertTrue(AuditEvent::where('acao', 'fiscal_interrompido')->exists());

        $posts = fn () => Http::recorded(fn ($r) => $r->method() === 'POST')->count();
        $antes = $posts();
        (new ProcessarDocumentoFiscal($d->id))->handle(app(Fiscal::class)); // tentativa que já estava na fila
        $this->assertSame($antes, $posts(), 'não envia mais');
        $this->assertSame('rejeitado', $d->fresh()->status);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->sefinAutoriza();
        $novo = app(Fiscal::class)->reprocessar($d->fresh(), $rec)->fresh();
        $this->assertSame(['autorizado', 1], [$novo->status, (int) $novo->numero_dps]);
    }

    public function test_parar_emissao_nao_abandona_nota_que_a_fazenda_ja_autorizou(): void
    {
        [$o, $d] = $this->pendenteNaSefin();
        $chave = str_repeat('5', 50);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/dps/*' => Http::response(['chaveAcesso' => $chave]), '*/danfse/*' => Http::response('%PDF-1.4'),
            '*/nfse/*' => Http::response(['nfseXmlGZipB64' => base64_encode(gzencode('<NFSe><nNFSe>7</nNFSe></NFSe>'))])]);
        $this->assertFalse(app(Fiscal::class)->interromper($d, $this->usuario(Papel::Recepcao, $this->unidade)));
        $this->assertSame(['autorizado', $chave, '7'], [$d->fresh()->status, $d->fresh()->chave_acesso, $d->fresh()->numero]);
    }

    /** Sem Http::fake: as opções de mTLS precisam passar pelo handler cURL real do Guzzle (erro visto na produção). */
    public function test_mtls_passa_pelo_curl_real_e_nao_deixa_chave_em_arquivo(): void
    {
        $this->guardarCertificado();
        Http::allowStrayRequests();
        $antes = glob('/dev/shm/oficina-*') ?: [];
        $n = new NfseNacional(2);
        $m = new \ReflectionMethod($n, 'http');
        try {
            $m->invoke($n, CertificadoDigital::sole()->certificado())->connectTimeout(1)->timeout(2)->get('https://127.0.0.1:1/');
            $this->fail('a porta 1 não deveria responder');
        } catch (ConnectionException) {
            $this->addToAssertionCount(1); // chegou a tentar conectar: as opções foram aceitas
        }
        unset($n, $m);
        gc_collect_cycles();
        $this->assertSame($antes, glob('/dev/shm/oficina-*') ?: [], 'chave apagada ao terminar');
    }

    public function test_emissao_real_exige_cpf_ou_cnpj_que_pode_ser_cadastrado_na_ficha(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake();
        $o = $this->aprovada();
        DB::table('clientes')->where('id', $o->cliente_id)->update(['documento' => null]);
        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        $this->entrarComo($rec)->post(route('fiscal.solicitar', $o))->assertSessionHasErrors(['fiscal' => 'Para emitir a nota, cadastre o CPF ou CNPJ na ficha do cliente.']);
        $this->assertSame(0, FiscalDocument::where('ordem_id', $o->id)->count());
        Http::assertNothingSent();

        $this->entrarComo($rec)->get("/ordens/{$o->numero}")->assertSee('Não cadastrado: necessário para a nota fiscal.');
        $this->entrarComo($rec)->get(route('clientes.show', $o->cliente_id))->assertSee('CPF ou CNPJ');
        $this->entrarComo($rec)->put(route('clientes.update', $o->cliente_id), ['nome' => 'Mariana Costa', 'telefone' => '61991234567', 'documento' => '529.982.247-25'])->assertSessionHasNoErrors();
        $this->assertSame('52998224725', DB::table('clientes')->where('id', $o->cliente_id)->value('documento'));
        $this->entrarComo($rec)->get("/ordens/{$o->numero}")->assertSee('529.982.247-25');
        $this->entrarComo($this->usuario(Papel::Mecanico, $this->unidade))->get("/ordens/{$o->numero}")->assertDontSee('529.982.247-25');
        $this->entrarComo($rec)->put(route('clientes.update', $o->cliente_id), ['nome' => 'Mariana Costa', 'telefone' => '61991234567', 'documento' => '123'])->assertSessionHasErrors('documento');

        $mec = $this->usuario(Papel::Mecanico, $this->unidade);
        $this->entrarComo($mec)->put(route('clientes.update', $o->cliente_id), ['nome' => 'Mariana Costa', 'telefone' => '61991234567', 'documento' => '11144477735']);
        $this->assertSame('52998224725', DB::table('clientes')->where('id', $o->cliente_id)->value('documento'), 'quem não vê contato não altera');
    }

    public function test_cancelamento_recusado_pela_fazenda_mostra_o_motivo_e_mantem_a_nota(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        $this->sefinAutoriza();
        $o = $this->aprovada();
        app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/eventos' => Http::response(['erros' => [['Codigo' => 'E0824', 'Descricao' => 'NFS-e sem identificação do tomador não pode ser cancelada']]], 400)]);
        $this->withoutExceptionHandling([ValidationException::class]);

        $this->entrarComo($this->usuario(Papel::Gerente, $this->unidade))->from("/ordens/{$o->numero}?aba=documentos")
            ->post(route('fiscal.cancelar', [$o, $d]), ['motivo' => 'Valor lançado errado na ordem de serviço'])->assertRedirect()->assertSessionHasErrors('fiscal');
        $this->assertSame('autorizado', $d->fresh()->status);
        $this->assertStringContainsString('E0824', session('errors')->first('fiscal'));
    }

    public function test_nfse_cancelamento_envia_evento_assinado(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        $this->sefinAutoriza();
        $o = $this->aprovada();
        app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();

        app(Fiscal::class)->cancelar($d, $this->usuario(Papel::Gerente, $this->unidade), 'Valor lançado errado na ordem de serviço');
        $this->assertSame('cancelado', $d->fresh()->status);
        $ev = collect($this->enviados)->first(fn ($r) => str_contains($r->url(), '/eventos'));
        $this->assertSame('https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse/'.$d->chave_acesso.'/eventos', $ev->url());
        $xml = gzdecode(base64_decode($ev['pedidoRegistroEventoXmlGZipB64']));
        $this->assertTrue(Signer::isSigned($xml, 'infPedReg'));
        $this->assertSame([], $this->errosXsd($xml, 'homologacao', 'pedRegEvento_v1.01.xsd'));
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        $this->assertStringContainsString('Id="PRE'.$d->chave_acesso.'101101"', $xml);
        $this->assertStringContainsString('<xMotivo>Valor lançado errado na ordem de serviço</xMotivo>', $xml);
    }

    public function test_producao_exige_proximo_numero_e_certificado(): void
    {
        config(['oficina.fiscal.modo' => 'producao']);
        Http::fake();
        $o = $this->aprovada();
        try {
            app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        } catch (\RuntimeException) {
        }
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame('pendente', $d->status);
        $this->assertStringContainsString('próximo número da NFS-e', $d->mensagem);
        $this->assertNull($d->numero_dps);

        Empresa::atual()->forceFill(['fiscal' => ['nfse_proximo_numero' => '19']])->save();
        try {
            (new ProcessarDocumentoFiscal($d->id))->handle(app(Fiscal::class));
        } catch (\RuntimeException) {
        }
        $this->assertStringContainsString('Certificado digital não enviado', $d->fresh()->mensagem);
        $this->assertSame(19, (int) $d->fresh()->numero_dps, 'produção continua a numeração do sistema antigo');
        Http::assertNothingSent();
    }

    // ---------- NF-e ----------

    public function test_nfe_monta_xml_valido_no_schema_e_chave_com_digito_correto(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Empresa::atual()->forceFill(['fiscal' => ['inscricao_estadual' => '0734567800155']])->save();
        $dados = ['tipo' => 'nfe', 'chave' => str_repeat('a', 64), 'fiscal' => DadosFiscais::atuais(), 'serie' => '1', 'numero_dps' => 8,
            'criado_em' => now(), 'valor_centavos' => 39000, 'ordem' => 'A-1', 'cliente' => 'Mariana Costa', 'cliente_documento' => '52998224725', 'cliente_email' => null,
            'cliente_local' => ['logradouro' => 'Rua A', 'numero' => '', 'complemento' => '', 'bairro' => 'Asa Sul', 'cidade' => 'Brasília', 'uf' => 'DF', 'cep' => '70040010'],
            'itens' => [['descricao' => 'Roda aro 17', 'quantidade' => '2', 'total_centavos' => 40000, 'ncm' => '87087090', 'codigo' => 5]], 'observacao' => 'Pedido 123 do cliente.'];
        $chave = NfeSefaz::chave($dados, self::CNPJ);
        $this->assertSame(44, strlen($chave));

        $xml = (new NfeSefaz(2))->xml($dados); // Make recalcula a chave e acusa divergência em getErrors()
        $tools = new Tools(json_encode(['atualizacao' => '2026-11-09 00:00:00', 'tpAmb' => 2, 'razaosocial' => 'Oficina Teste Ltda', 'siglaUF' => 'DF',
            'cnpj' => self::CNPJ, 'schemes' => 'PL_010_V1.30', 'versao' => '4.00']), CertificadoDigital::atual()->certificado());
        $assinado = $tools->signNFe($xml); // valida no XSD antes de assinar
        $this->assertStringContainsString('Id="NFe'.$chave.'"', $assinado);
        foreach (['<vDesc>10.00</vDesc>', '<vNF>390.00</vNF>', '<CSOSN>102</CSOSN>', '<enderDest>', '<nro>SN</nro>', '<cMun>5300108</cMun>', '<CFOP>5102</CFOP>', '<tpAmb>2</tpAmb>', 'SEM VALOR FISCAL', '<infCpl>OS A-1. Pedido 123 do cliente. Documento emitido por ME'] as $t) {
            $this->assertStringContainsString($t, $assinado);
        }
    }

    public function test_pdf_da_nfse_pode_ser_buscado_depois_e_voltar_nao_cai_no_logo(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        $this->sefinAutoriza();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $chave = str_repeat('5', 50);
        Http::fake(['*/dps/*' => Http::response('', 404), '*/nfse' => Http::response(['chaveAcesso' => $chave, 'nfseXmlGZipB64' => base64_encode(gzencode('<NFSe><nNFSe>9</nNFSe></NFSe>'))], 201),
            '*/danfse/*' => Http::sequence()->push('', 404)->push('', 404)->push('%PDF-1.4 ok', 200)]);
        $o = $this->aprovada();
        $rec = $this->usuario(Papel::Recepcao, $this->unidade);
        app(Fiscal::class)->solicitar($o, $rec);
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame('autorizado', $d->status);
        $this->assertNull($d->arquivo);

        $pag = "/ordens/{$o->numero}?aba=documentos";
        $this->entrarComo($rec)->get($pag)->assertSee('Baixar PDF')->assertHeader('Referrer-Policy', 'same-origin');
        $this->entrarComo($rec)->from($pag)->get(route('fiscal.baixar', [$o, $d, 'pdf' => 1]))->assertRedirect($pag)->assertSessionHasErrors('fiscal');
        $this->entrarComo($rec)->get(route('fiscal.baixar', [$o, $d, 'pdf' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($d->fresh()->arquivo);
    }

    public function test_danfse_e_gerado_do_xml_quando_a_sefin_nao_entrega(): void
    {
        $xml = file_get_contents(base_path('tests/fixtures/nfse-autorizada.xml'));
        $this->assertStringStartsWith('%PDF', Danfse::gerar($xml));
        $this->assertNull(Danfse::gerar('<NFSe/>'));

        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake(['*/danfse/*' => Http::response('', 404)]);
        $o = $this->aprovada();
        $d = FiscalDocument::create(['ordem_id' => $o->id, 'unidade_id' => $o->unidade_id, 'orcamento_id' => $o->orcamentoAprovado->id, 'tipo' => 'nfse', 'valor_centavos' => 3000, 'status' => 'autorizado',
            'provedor' => 'homologacao', 'solicitado_por' => $this->usuario(Papel::Recepcao, $this->unidade)->id, 'chave_idempotencia' => bin2hex(random_bytes(16)), 'ambiente' => 2, 'numero' => '1',
            'chave_acesso' => str_repeat('5', 50), 'xml' => 'fiscal/n.xml']);
        Storage::disk('local')->put('fiscal/n.xml', $xml);
        $this->entrarComo($this->usuario(Papel::Recepcao, $this->unidade))->get(route('fiscal.baixar', [$o, $d, 'pdf' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** XSDs oficiais de cada ambiente (produção: v1.01; produção restrita: leiaute de 20/10/2026). */
    private function errosXsd(string $xml, string $ambiente, string $xsd): array
    {
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument;
        $dom->loadXML($xml);
        $dom->schemaValidate(base_path("tests/fixtures/xsd-nfse/{$ambiente}/{$xsd}"));
        $erros = array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_use_internal_errors(false);

        return $erros;
    }

    public function test_dps_assinada_passa_no_schema_oficial_dos_dois_ambientes(): void
    {
        $this->guardarCertificado();
        $cert = CertificadoDigital::sole()->certificado();
        $d = ['fiscal' => DadosFiscais::atuais(), 'serie' => '3', 'numero_dps' => 1, 'valor_centavos' => 3000, 'ordem' => 'A-1', 'cliente' => 'Mariana Costa',
            'cliente_documento' => '52998224725', 'cliente_email' => 'm@exemplo.test', 'itens' => [['descricao' => 'Alinhamento', 'quantidade' => '1']]];
        foreach ([1 => 'producao', 2 => 'homologacao'] as $amb => $nome) {
            $xml = Signer::sign($cert, (new NfseNacional($amb))->dps($d), 'infDPS', 'Id', OPENSSL_ALGO_SHA256, [true, false, null, null], 'DPS');
            $this->assertSame([], $this->errosXsd($xml, $nome, 'DPS_v1.01.xsd'), $nome);
        }
    }

    public function test_nfse_informa_finalidade_so_no_leiaute_da_homologacao(): void
    {
        $d = ['fiscal' => DadosFiscais::atuais(), 'serie' => '3', 'numero_dps' => 1, 'valor_centavos' => 3000, 'ordem' => 'A-1', 'cliente' => 'X', 'itens' => []];
        $this->assertStringContainsString('<tpEmit>1</tpEmit><finNFSe>0</finNFSe><cLocEmi>', preg_replace('/>\s+</', '><', (new NfseNacional(2))->dps($d)));
        $this->assertStringNotContainsString('finNFSe', (new NfseNacional(1))->dps($d), 'produção segue o leiaute aceito hoje');
    }

    public function test_nfe_sem_cpf_ou_endereco_no_df_e_recusada_antes_de_enviar(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Empresa::atual()->forceFill(['fiscal' => ['inscricao_estadual' => '0734567800155']])->save();
        Http::fake();
        $o = $this->aprovada([['descricao' => 'Válvula', 'quantidade' => '1', 'preco' => '20', 'tipo' => 'produto']]);
        app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame('rejeitado', $d->status);
        $this->assertStringContainsString('endereço completo do cliente', $d->mensagem);
        Http::assertNothingSent();
    }

    public function test_municipio_e_encontrado_sem_acento_e_por_uf(): void
    {
        $this->assertSame('3550308', Municipios::codigo('SP', 'São Paulo'));
        $this->assertSame('5208707', Municipios::codigo('go', ' goiânia '));
        $this->assertNull(Municipios::codigo('SP', 'Cidade Inexistente'));
    }

    public function test_nfe_para_fora_do_df_segue_o_sistema_antigo_e_passa_no_schema(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Empresa::atual()->forceFill(['fiscal' => ['inscricao_estadual' => '0734567800155']])->save();
        $dados = ['tipo' => 'nfe', 'chave' => str_repeat('b', 64), 'fiscal' => DadosFiscais::atuais(), 'serie' => '1', 'numero_dps' => 9, 'criado_em' => now(), 'valor_centavos' => 40000,
            'ordem' => 'A-2', 'cliente' => 'Cliente SP', 'cliente_documento' => '52998224725', 'cliente_email' => null,
            'cliente_local' => ['logradouro' => 'Rua B', 'numero' => '5', 'complemento' => '', 'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000'],
            'itens' => [['descricao' => 'Roda', 'quantidade' => '1', 'total_centavos' => 40000, 'ncm' => '87087090', 'codigo' => 5]]];
        $tools = new Tools(json_encode(['atualizacao' => '2026-11-09 00:00:00', 'tpAmb' => 2, 'razaosocial' => 'Oficina Teste Ltda', 'siglaUF' => 'DF', 'cnpj' => self::CNPJ, 'schemes' => 'PL_010_V1.30', 'versao' => '4.00']), CertificadoDigital::atual()->certificado());
        $xml = $tools->signNFe((new NfeSefaz(2))->xml($dados));
        foreach (['<idDest>2</idDest>', '<CFOP>6108</CFOP>', '<indIEDest>9</indIEDest>', '<indFinal>1</indFinal>', '<cMun>3550308</cMun>', '<UF>SP</UF>', '<pICMSInter>12.00</pICMSInter>', '<vICMSUFDest>0.00</vICMSUFDest>'] as $t) {
            $this->assertStringContainsString($t, $xml);
        }
    }

    public function test_nfe_para_cidade_desconhecida_avisa_antes_de_enviar(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Empresa::atual()->forceFill(['fiscal' => ['inscricao_estadual' => '0734567800155']])->save();
        Http::fake();
        $o = $this->aprovada([['descricao' => 'Válvula', 'quantidade' => '1', 'preco' => '20', 'tipo' => 'produto']]);
        DB::table('clientes')->where('id', $o->cliente_id)->update(['logradouro' => 'Rua A', 'bairro' => 'Centro', 'cidade' => 'Cidade Inexistente', 'uf' => 'SP']);
        app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame('rejeitado', $d->status);
        $this->assertStringContainsString('Confira a cidade', $d->mensagem);
        Http::assertNothingSent();
    }

    public function test_nfe_sem_inscricao_estadual_nao_envia(): void
    {
        config(['oficina.fiscal.modo' => 'homologacao']);
        $this->guardarCertificado();
        Http::fake();
        $o = $this->aprovada([['descricao' => 'Válvula', 'quantidade' => '1', 'preco' => '20', 'tipo' => 'produto']]);
        DB::table('clientes')->where('id', $o->cliente_id)->update(['logradouro' => 'Rua A', 'bairro' => 'Asa Sul', 'cidade' => 'Brasília', 'uf' => 'DF']);
        try {
            app(Fiscal::class)->solicitar($o, $this->usuario(Papel::Recepcao, $this->unidade));
        } catch (\RuntimeException) {
        }
        $d = FiscalDocument::where('ordem_id', $o->id)->sole();
        $this->assertSame(['nfe', 'pendente'], [$d->tipo, $d->status]);
        $this->assertStringContainsString('inscrição estadual', $d->mensagem);
        Http::assertNothingSent();
    }
}
