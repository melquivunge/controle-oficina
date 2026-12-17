<?php

namespace App\Integracoes\Boleto;

use App\Models\Boleto;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Banco Inter, API Cobrança v3 (boleto com Pix): https://developers.inter.co/references/cobranca-bolepix
 * OAuth2 client credentials + certificado do cliente (mTLS). Segredos só em variáveis de ambiente e na pasta montada.
 */
class InterBoleto implements ProvedorBoleto
{
    /** Dias após o vencimento em que o boleto ainda pode ser pago (máximo do banco); depois expira sozinho. */
    public const DIAS_APOS_VENCIMENTO = 60;

    private const BASE = '/cobranca/v3/cobrancas';

    public function nome(): string
    {
        return 'inter';
    }

    public function emitir(Boleto $boleto): string
    {
        $r = $this->pedir('post', self::BASE, [
            'seuNumero' => $boleto->seu_numero,
            'valorNominal' => $boleto->valor_centavos / 100, // json_encode gera o decimal exato de 2 casas (serialize_precision = -1)
            'dataVencimento' => $boleto->vencimento->format('Y-m-d'),
            'numDiasAgenda' => self::DIAS_APOS_VENCIMENTO,
            'pagador' => $boleto->pagador,
            'multa' => ['codigo' => 'PERCENTUAL', 'taxa' => (float) $boleto->multa_percentual],
            'mora' => ['codigo' => 'TAXAMENSAL', 'taxa' => (float) $boleto->juros_mensal_percentual],
            'mensagem' => array_filter(['linha1' => 'Ordem de servico '.$boleto->ordem->numero, 'linha2' => ($c = $boleto->ordem->chassiNota()) ? 'Chassi '.$c : null]),
        ]);

        return (string) ($r->json('codigoSolicitacao') ?: throw new RuntimeException('Inter respondeu sem o código da cobrança.'));
    }

    public function buscar(Boleto $boleto): ?string
    {
        $venc = $boleto->vencimento->format('Y-m-d');
        // Filtro por vencimento; a comparação do "seu número" é feita aqui para não depender do filtro do banco.
        for ($pagina = 0; $pagina < 50; $pagina++) {
            $r = $this->pedir('get', self::BASE, ['dataInicial' => $venc, 'dataFinal' => $venc, 'filtrarDataPor' => 'VENCIMENTO',
                'seuNumero' => $boleto->seu_numero, 'paginacao.itensPorPagina' => 100, 'paginacao.paginaAtual' => $pagina]);
            $lista = $r->json('cobrancas');
            if (! is_array($lista)) {
                throw new RuntimeException('Inter respondeu a busca em formato inesperado.');
            }
            foreach ($lista as $c) {
                if (($c['cobranca']['seuNumero'] ?? null) === $boleto->seu_numero) {
                    return (string) $c['cobranca']['codigoSolicitacao'];
                }
            }
            if ($r->json('ultimaPagina', count($lista) < 100)) {
                return null;
            }
        }
        throw new RuntimeException('Busca no Inter com páginas demais; emissão não repetida por segurança.');
    }

    public function consultar(string $codigo): array
    {
        $r = $this->pedir('get', self::BASE.'/'.rawurlencode($codigo));
        $recebido = $r->json('cobranca.valorTotalRecebido'); // texto "1234.56"

        return [
            'situacao' => (string) ($r->json('cobranca.situacao') ?: throw new RuntimeException('Inter respondeu sem a situação da cobrança.')),
            'seu_numero' => $r->json('cobranca.seuNumero'),
            'recebido_centavos' => is_numeric($recebido) ? (int) round((float) $recebido * 100) : null,
            'origem' => $r->json('cobranca.origemRecebimento'), 'data' => $r->json('cobranca.dataSituacao'),
            'nosso_numero' => $r->json('boleto.nossoNumero'), 'linha_digitavel' => $r->json('boleto.linhaDigitavel'),
            'codigo_barras' => $r->json('boleto.codigoBarras'), 'copia_e_cola' => $r->json('pix.pixCopiaECola'),
        ];
    }

    public function cancelar(string $codigo, string $motivo): void
    {
        $this->pedir('post', self::BASE.'/'.rawurlencode($codigo).'/cancelar', ['motivoCancelamento' => mb_substr($motivo, 0, 50)]);
    }

    public function pdf(Boleto $boleto): string
    {
        $pdf = base64_decode((string) $this->pedir('get', self::BASE.'/'.rawurlencode((string) $boleto->codigo_solicitacao).'/pdf')->json('pdf'), true);
        if (! $pdf || ! str_starts_with($pdf, '%PDF')) {
            throw new RuntimeException('Inter não devolveu um PDF válido.');
        }

        return $pdf;
    }

    /** Cadastra o endereço que recebe os avisos de pagamento. */
    public function registrarWebhook(string $url): void
    {
        $this->pedir('put', self::BASE.'/webhook', ['webhookUrl' => $url]);
    }

    private function pedir(string $metodo, string $caminho, array $dados = []): Response
    {
        $enviar = fn () => $this->cliente()->withToken($this->token())->{$metodo}($caminho, $dados ?: null);
        $r = $enviar();
        if ($r->status() === 401) { // token vencido ou revogado antes do prazo: pede outro uma única vez
            Cache::forget($this->chaveToken());
            $r = $enviar();
        }
        if ($r->successful()) {
            return $r;
        }
        $detalhe = collect([$r->json('title'), $r->json('detail')])->concat(collect($r->json('violacoes'))->map(fn ($v) => is_array($v) ? ($v['propriedade'] ?? '').': '.($v['razao'] ?? '') : null))
            ->filter(fn ($x) => is_string($x) && $x !== '')->implode(' · ');
        $mensagem = mb_substr("Inter respondeu {$r->status()}".($detalhe ? ": {$detalhe}" : ''), 0, 400);
        throw in_array($r->status(), [400, 403, 404, 409, 422], true) ? new BoletoRecusado($mensagem) : new RuntimeException($mensagem);
    }

    private function token(): string
    {
        if ($t = Cache::get($this->chaveToken())) {
            return Crypt::decryptString($t);
        }
        $r = $this->cliente()->asForm()->post('/oauth/v2/token', ['client_id' => config('oficina.boleto.client_id'), 'client_secret' => config('oficina.boleto.client_secret'),
            'grant_type' => 'client_credentials', 'scope' => 'boleto-cobranca.read boleto-cobranca.write']);
        $token = $r->successful() ? (string) $r->json('access_token') : '';
        if ($token === '') {
            throw new RuntimeException("Login no Inter falhou ({$r->status()}). Confira credenciais e certificado."); // nunca inclui o corpo
        }
        Cache::put($this->chaveToken(), Crypt::encryptString($token), max(60, (int) $r->json('expires_in', 3600) - 300));

        return $token;
    }

    private function chaveToken(): string
    {
        return 'inter-token-'.substr(hash('sha256', (string) config('oficina.boleto.client_id')), 0, 12);
    }

    private function cliente(): PendingRequest
    {
        $c = config('oficina.boleto');
        if (blank($c['client_id']) || blank($c['client_secret'])) {
            throw new RuntimeException('Credenciais do Inter ausentes no ambiente.');
        }

        return Http::baseUrl($c['url'])->acceptJson()->asJson()->connectTimeout(10)->timeout(30)->withoutRedirecting()
            ->withOptions(['cert' => $c['certificado'], 'ssl_key' => $c['chave']]);
    }
}
