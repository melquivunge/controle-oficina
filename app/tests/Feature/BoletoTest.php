<?php

namespace Tests\Feature;

use App\Enums\Papel;
use App\Http\Controllers\Webhooks\BoletoWebhookController;
use App\Integracoes\Boleto\InterBoleto;
use App\Integracoes\Boleto\ProvedorBoleto;
use App\Integracoes\Boleto\ProvedorIndisponivel;
use App\Integracoes\Boleto\SimuladorBoleto;
use App\Models\Boleto;
use App\Models\MessageDelivery;
use App\Models\Ordem;
use App\Models\Pagamento;
use App\Models\Unidade;
use App\Models\User;
use App\Services\Boletos;
use App\Services\Combinados;
use App\Services\Entradas;
use App\Services\Financeiro;
use App\Services\Orcamentos;
use App\Services\Ordens;
use App\Support\Fuso;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BoletoTest extends TestCase
{
    private Unidade $unidade;
    private User $gerente;
    private User $recepcao;
    private User $mecanico;
    private Ordem $ordem;
    private string $venc;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['oficina.integracoes' => 'simulado', 'oficina.boleto.provedor' => null, 'oficina.pix.permite_simular_pagamento' => true]);
        $this->unidade = Unidade::factory()->create(['codigo' => 'ASN']);
        $this->unidade->forceFill(['emite_boleto' => true])->save();
        $this->gerente = $this->usuario(Papel::Gerente, $this->unidade);
        $this->recepcao = $this->usuario(Papel::Recepcao, $this->unidade);
        $this->mecanico = $this->usuario(Papel::Mecanico, $this->unidade);
        $o = app(Entradas::class)->registrar($this->recepcao, ['unidade_id' => $this->unidade->id, 'nome' => 'Mariana Souza', 'telefone' => '61991234567', 'placa' => 'ABC1D23', 'motivo' => 'x']);
        $o->cliente->forceFill(['documento' => '52998224725', 'cep' => '70000000', 'logradouro' => 'Quadra 1', 'numero' => '10', 'bairro' => 'Asa Norte', 'cidade' => 'Brasília', 'uf' => 'DF'])->save();
        app(Ordens::class)->iniciarDiagnostico($o, $this->mecanico);
        $this->aprovar($o, '1000');
        $this->ordem = $o->fresh();
        $this->venc = now(Fuso::LOCAL)->addDays(10)->format('Y-m-d');
    }

    private function aprovar(Ordem $o, string $preco): void
    {
        $s = app(Orcamentos::class);
        $v = $s->salvarRascunho($o, $this->gerente, [['descricao' => 'Serviço', 'quantidade' => '1', 'preco' => $preco]]);
        $s->enviar($v, $this->gerente);
        $s->decidir($v->id, $o->id, 'aprovado', 'link_cliente');
    }

    private function emitir(string $valor = '1000,00', ?User $quem = null)
    {
        return $this->entrarComo($quem ?? $this->recepcao)->post(route('pagamentos.agora', $this->ordem), ['forma_agora' => 'boleto', 'valor_agora' => $valor, 'vencimento_boleto' => $this->venc]);
    }

    private function saldo(): int
    {
        return app(Financeiro::class)->resumo($this->ordem)['saldo'];
    }

    public function test_emite_paga_e_quita_sem_creditar_duas_vezes(): void
    {
        $this->emitir()->assertSessionHasNoErrors();
        $b = Boleto::sole();
        $this->assertSame('aberto', $b->status);
        $this->assertSame('OS'.$b->id, $b->seu_numero);
        $this->assertSame(100000, $this->saldo()); // emitir não quita
        $this->get(route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']))->assertOk()->assertSee('Aguardando pagamento')->assertSee($b->linha_digitavel);
        $this->get(route('boletos.pdf', [$this->ordem, $b]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->post(route('boletos.simular', [$this->ordem, $b]))->assertSessionHasNoErrors();
        app(Boletos::class)->sincronizar($b->id);
        $p = Pagamento::sole();
        $this->assertSame(['boleto', 'confirmado', 100000], [$p->meio, $p->status, $p->valor_centavos]);
        $this->assertSame(0, $this->saldo());
        $this->get(route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']))->assertOk()->assertSee('Boleto (confirmado pelo banco)');
        $f = app(Financeiro::class)->fecharCaixa($this->unidade->id, Fuso::exibir(now(), 'Y-m-d'), $this->gerente, 0, null);
        $this->assertSame(100000, (int) $f->fresh()->boleto_confirmado_centavos);
    }

    public function test_tela_acompanha_so_enquanto_o_banco_nao_responde(): void
    {
        $this->emitir()->assertSessionHasNoErrors();
        $b = Boleto::sole();
        $estados = [];
        foreach (['criando' => 1, 'emitindo' => 1, 'cancelando' => 1, 'aberto' => 0, 'falha' => 0] as $status => $acompanha) {
            $b->update(['status' => $status]);
            $html = $this->get(route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']))->assertOk()->assertSee('data-acompanhar="'.$acompanha.'"', false)->getContent();
            preg_match('/id="boletos" data-estado="(\w+)"/', $html, $m);
            $estados[] = $m[1];
        }
        $this->assertCount(5, array_unique($estados)); // a tela só troca o bloco quando o estado muda
    }

    public function test_juros_do_atraso_nao_entram_no_valor_da_os_e_excesso_vai_para_revisao(): void
    {
        $this->emitir('500,00');
        $this->emitir('500,00');
        [$a, $b] = Boleto::orderBy('id')->get()->all();
        $this->travel(40)->days(); // 30 dias após o vencimento: 2% + 1% = R$ 15,00
        (new SimuladorBoleto)->simularPagamento($a->codigo_solicitacao, 51500);
        (new SimuladorBoleto)->simularPagamento($b->codigo_solicitacao, 60000);
        app(Boletos::class)->sincronizar($a->id);
        app(Boletos::class)->sincronizar($b->id);
        $pa = Pagamento::where('boleto_id', $a->id)->sole();
        $this->assertSame(['confirmado', 50000], [$pa->status, $pa->valor_centavos]);
        $this->assertSame(51500, (int) $a->fresh()->recebido_centavos);
        $this->assertSame('em_revisao', Pagamento::where('boleto_id', $b->id)->value('status'));
        $this->assertSame(50000, $this->saldo());
    }

    public function test_pagamento_menor_fica_em_revisao(): void
    {
        $this->emitir();
        (new SimuladorBoleto)->simularPagamento(Boleto::sole()->codigo_solicitacao, 40000);
        app(Boletos::class)->sincronizar(Boleto::sole()->id);
        $this->assertSame('em_revisao', Pagamento::sole()->status);
        $this->assertSame(100000, $this->saldo());
    }

    public function test_permissao_unidade_liberacao_e_limites_no_servidor(): void
    {
        $outra = Unidade::factory()->create(['codigo' => 'TAG']);
        $this->emitir(quem: $this->mecanico)->assertForbidden();
        $this->emitir(quem: $this->usuario(Papel::Gerente, $outra))->assertForbidden();
        $this->emitir('1000,01')->assertSessionHasErrors('boleto');
        $this->emitir('1,00')->assertSessionHasErrors('boleto');
        $this->emitir('600,00')->assertSessionHasNoErrors();
        $this->emitir('500,00')->assertSessionHasErrors('boleto'); // 600 + 500 > saldo
        $this->assertSame(1, Boleto::count());
        $b = Boleto::sole();
        foreach (['cancelar', 'enviar', 'simular'] as $acao) {
            $this->entrarComo($this->usuario(Papel::Gerente, $outra))->post(route("boletos.{$acao}", [$this->ordem, $b]), ['motivo_boleto' => 'tentativa'])->assertForbidden();
        }
        $this->get(route('boletos.pdf', [$this->ordem, $b]))->assertForbidden();

        $this->unidade->forceFill(['emite_boleto' => false])->save();
        $this->emitir('100,00')->assertSessionHasErrors('boleto');
        $this->entrarComo($this->gerente)->put(route('recebedores.boleto', $this->unidade), ['emite_boleto' => 1])->assertForbidden();
        $this->entrarComo(User::factory()->proprietario()->create())->put(route('recebedores.boleto', $this->unidade), ['emite_boleto' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($this->unidade->fresh()->emite_boleto);
        $this->get(route('recebedores.index'))->assertOk()->assertSee('Desligar boleto');
    }

    public function test_cliente_sem_endereco_nao_emite(): void
    {
        $this->ordem->cliente->forceFill(['cep' => null, 'documento' => null])->save();
        $this->emitir()->assertSessionHasErrors('boleto');
        $this->get(route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']))->assertSee('Falta: CPF ou CNPJ, CEP');
    }

    public function test_boleto_e_uma_forma_de_pagamento_so_onde_esta_liberado(): void
    {
        $url = route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']);
        $this->entrarComo($this->recepcao)->get($url)->assertOk()->assertSee('name="forma_agora" value="boleto"', false)->assertDontSee('id="boletos"', false);
        $this->unidade->forceFill(['emite_boleto' => false])->save();
        $this->get($url)->assertOk()->assertDontSee('name="forma_agora" value="boleto"', false);
    }

    public function test_restante_do_pagamento_dividido_pode_ser_boleto(): void
    {
        $this->entrarComo($this->gerente)->post(route('pagamentos.dividido', $this->ordem), ['modo' => 'parte', 'valor_agora' => '400,00', 'forma_agora' => 'dinheiro',
            'futuras' => [['vencimento' => $this->venc, 'valor' => '', 'meio' => 'boleto']]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('parcelas_previstas', ['meio_previsto' => 'boleto', 'valor_centavos' => 60000]);
    }

    public function test_parcelas_do_combinado_usam_valor_do_servidor_e_travam_o_combinado(): void
    {
        $c = app(Combinados::class)->registrar($this->ordem, $this->gerente, [['valor_centavos' => 40000, 'vencimento' => $this->venc, 'meio_previsto' => 'boleto'],
            ['valor_centavos' => 60000, 'vencimento' => now()->addDays(40)->format('Y-m-d')]]);
        $ids = $c->parcelas->pluck('id')->all();
        $this->entrarComo($this->recepcao)->get(route('ordens.show', ['ordem' => $this->ordem, 'aba' => 'pagamentos']))->assertOk()->assertSee('Emitir boleto das parcelas combinadas');
        $this->post(route('boletos.emitir', $this->ordem), ['parcelas' => $ids, 'valor_agora' => '1,00'])->assertSessionHasNoErrors();
        $this->assertSame([40000, 60000], Boleto::orderBy('id')->pluck('valor_centavos')->all());
        $this->post(route('boletos.emitir', $this->ordem), ['parcelas' => [$ids[0]]])->assertSessionHasErrors('boleto');
        $this->entrarComo($this->gerente)->post(route('combinados.cancelar', $this->ordem), ['motivo_combinado' => 'mudou tudo'])->assertSessionHasErrors('motivo_combinado');
        foreach (Boleto::all() as $b) {
            $this->post(route('boletos.cancelar', [$this->ordem, $b]), ['motivo_boleto' => 'cliente pediu'])->assertSessionHasNoErrors();
            $this->assertSame('cancelado', $b->fresh()->status);
        }
        $this->post(route('combinados.cancelar', $this->ordem), ['motivo_combinado' => 'mudou tudo'])->assertSessionHasNoErrors();
    }

    public function test_nova_versao_e_ordem_cancelada_cancelam_boletos_e_pagamento_tardio_vai_para_revisao(): void
    {
        $this->emitir();
        $b = Boleto::sole();
        $this->aprovar($this->ordem, '1200');
        $this->assertSame('cancelado', $b->fresh()->status);
        DB::table('simulador_boletos')->where('codigo', $b->codigo_solicitacao)->update(['situacao' => 'RECEBIDO', 'recebido_centavos' => 100000]);
        app(Boletos::class)->sincronizar($b->id);
        $this->assertSame('em_revisao', Pagamento::sole()->status);

        $this->emitir('1200,00')->assertSessionHasNoErrors();
        app(Ordens::class)->cancelar($this->ordem->fresh(), 'cliente desistiu', $this->gerente);
        $this->assertSame('cancelado', Boleto::orderByDesc('id')->first()->status);
    }

    public function test_whatsapp_leva_ao_portal_com_pdf_so_da_propria_ordem(): void
    {
        $this->emitir();
        $b = Boleto::sole();
        $this->post(route('boletos.enviar', [$this->ordem, $b]))->assertSessionHasNoErrors();
        $this->assertSame('enviado', MessageDelivery::where('tipo', 'boleto')->sole()->status);
        $token = app(Orcamentos::class)->novoLink($this->ordem, $this->gerente);
        $this->get(route('portal.show', $token))->assertOk()->assertSee('Abrir boleto em PDF')->assertSee($b->linha_digitavel);
        $this->get(route('portal.boleto', [$token, $b->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('portal.boleto', [$token, $b->id + 1]))->assertNotFound();
        $this->get(route('portal.boleto', [str_repeat('x', 48), $b->id]))->assertNotFound();
    }

    public function test_webhook_exige_segredo_e_nao_confia_no_corpo(): void
    {
        $this->emitir();
        $b = Boleto::sole();
        $corpo = [['codigoSolicitacao' => $b->codigo_solicitacao, 'situacao' => 'RECEBIDO', 'valorTotalRecebido' => '1000.00', 'dataHoraSituacao' => '2026-12-11T10:00:00']];
        $this->postJson('/webhooks/boleto/inter/errado', $corpo)->assertNotFound();
        $url = '/webhooks/boleto/inter/'.BoletoWebhookController::segredo();
        $this->postJson($url, $corpo)->assertOk();
        $this->assertSame(0, Pagamento::count()); // o banco ainda diz "em aberto"
        (new SimuladorBoleto)->simularPagamento($b->codigo_solicitacao);
        $this->postJson($url, $corpo)->assertOk();
        $this->postJson($url, $corpo)->assertOk();
        $this->assertSame(1, Pagamento::count());
        $this->postJson($url, ['lixo'])->assertOk();
    }

    public function test_escolha_do_provedor_falha_fechada(): void
    {
        config(['oficina.boleto.provedor' => 'inter']);
        $this->assertInstanceOf(InterBoleto::class, app(ProvedorBoleto::class));
        $padrao = config('database.default');
        config(['database.default' => 'demo']);
        $this->assertInstanceOf(SimuladorBoleto::class, app(ProvedorBoleto::class));
        config(['database.default' => $padrao, 'oficina.boleto.provedor' => null, 'oficina.integracoes' => 'real']);
        $this->assertInstanceOf(ProvedorIndisponivel::class, app(ProvedorBoleto::class));
        $this->emitir();
        $this->assertSame('falha', Boleto::sole()->status);
    }

    private function inter(): void
    {
        config(['oficina.boleto.provedor' => 'inter', 'oficina.boleto.client_id' => 'id-teste', 'oficina.boleto.client_secret' => 'segredo-teste']);
    }

    private function detalhe(string $situacao, array $mais = []): array
    {
        return ['cobranca' => ['seuNumero' => Boleto::max('seu_numero'), 'situacao' => $situacao, 'dataSituacao' => Fuso::exibir(now(), 'Y-m-d')] + $mais,
            'boleto' => ['nossoNumero' => '123', 'linhaDigitavel' => '07790001', 'codigoBarras' => '0779'], 'pix' => ['pixCopiaECola' => '000201']];
    }

    public function test_inter_envia_o_formato_da_documentacao_e_baixa_pelo_valor_consultado(): void
    {
        $this->inter();
        $situacao = 'A_RECEBER';
        Http::fake(function (Request $r) use (&$situacao) {
            return match (true) {
                str_ends_with($r->url(), '/oauth/v2/token') => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
                $r->method() === 'POST' => Http::response(['codigoSolicitacao' => 'uuid-1']),
                default => Http::response($this->detalhe($situacao, $situacao === 'RECEBIDO' ? ['valorTotalRecebido' => '1000.00', 'origemRecebimento' => 'PIX'] : [])),
            };
        });
        $this->ordem->forceFill(['chassi' => 'VP918595'])->save(); // OS sem placa da concessionária: chassi no boleto (17/12/2026)
        $this->emitir()->assertSessionHasNoErrors();
        $b = Boleto::sole();
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['mensagem']['linha2'] ?? null) === 'Chassi VP918595');
        $this->assertSame(['aberto', 'uuid-1', '07790001', '000201'], [$b->status, $b->codigo_solicitacao, $b->linha_digitavel, $b->copia_e_cola]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cobranca/v3/cobrancas') && $r->hasHeader('Authorization', 'Bearer tok')
            && $r['seuNumero'] === $b->seu_numero && $r['valorNominal'] == 1000 && $r['dataVencimento'] === $this->venc && $r['multa'] == ['codigo' => 'PERCENTUAL', 'taxa' => 2]
            && $r['mora'] == ['codigo' => 'TAXAMENSAL', 'taxa' => 1] && $r['pagador']['cpfCnpj'] === '52998224725' && $r['pagador']['tipoPessoa'] === 'FISICA' && $r['pagador']['ddd'] === '61');
        $situacao = 'RECEBIDO';
        app(Boletos::class)->sincronizar($b->id);
        $this->assertSame(0, $this->saldo());
        $this->assertSame('PIX', $b->fresh()->origem_recebimento);
        $this->assertStringNotContainsString('52998224725', (string) DB::table('boletos')->value('pagador')); // criptografado
    }

    public function test_resposta_perdida_procura_antes_de_emitir_de_novo(): void
    {
        $this->inter();
        $posts = 0;
        Http::fake(function (Request $r) use (&$posts) {
            if (str_ends_with($r->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($r->method() === 'POST') {
                $posts++;
                throw new ConnectionException('tempo esgotado');
            }

            return str_contains($r->url(), 'uuid-9') ? Http::response($this->detalhe('A_RECEBER'))
                : Http::response(['ultimaPagina' => true, 'cobrancas' => [['cobranca' => ['seuNumero' => Boleto::max('seu_numero'), 'codigoSolicitacao' => 'uuid-9']]]]);
        });
        try {
            app(Boletos::class)->emitirSaldo($this->ordem, $this->recepcao, 100000, $this->venc);
        } catch (ConnectionException) {
        }
        $b = Boleto::sole();
        $this->assertSame('criando', $b->status);
        $this->travel(5)->minutes();
        $this->artisan('oficina:conciliar-boletos')->assertSuccessful();
        $this->assertSame(['aberto', 'uuid-9', 1], [$b->fresh()->status, $b->fresh()->codigo_solicitacao, $posts]);
    }

    public function test_recusa_do_inter_vira_falha_com_motivo_e_pendencia(): void
    {
        $this->inter();
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/oauth/v2/token') ? Http::response(['access_token' => 'tok'])
            : Http::response(['title' => 'Requisição inválida', 'violacoes' => [['propriedade' => 'pagador.cep', 'razao' => 'CEP inválido']]], 400));
        $this->emitir();
        $this->assertSame('falha', Boleto::sole()->status);
        $this->assertStringContainsString('CEP inválido', Boleto::sole()->erro);
        $this->entrarComo($this->gerente)->get('/pendencias')->assertOk()->assertSee('Boleto não emitido');
        $this->assertSame(1000_00, app(Boletos::class)->saldoSemBoleto($this->ordem)); // pode emitir de novo
    }
}
