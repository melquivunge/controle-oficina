<?php

namespace App\Http\Controllers;

use App\Integracoes\Boleto\SimuladorBoleto;
use App\Jobs\SincronizarBoleto;
use App\Models\Boleto;
use App\Models\Ordem;
use App\Services\Boletos;
use App\Support\Dinheiro;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Permissão "cobrar" e unidade são conferidas em App\Services\Boletos. */
class BoletoController extends Controller
{
    public function __construct(private Boletos $boletos) {}

    public function emitir(Request $request, Ordem $ordem)
    {
        $request->validate(['parcelas' => ['nullable', 'array', 'max:12'], 'parcelas.*' => ['integer'], 'valor_boleto' => ['nullable', 'string', 'max:20'], 'vencimento_boleto' => ['nullable', 'string', 'max:10']]);
        if ($request->boolean('por_parcela')) {
            $n = count($this->boletos->emitirParcelas($ordem, $request->user(), array_map('intval', array_values($request->input('parcelas', [])))));
        } else {
            $this->boletos->emitirSaldo($ordem, $request->user(), $this->centavos($request->input('valor_boleto')), (string) $request->input('vencimento_boleto'));
            $n = 1;
        }

        return $this->voltar($ordem, $n === 1 ? 'Boleto enviado para registro no banco. Atualize a página em alguns segundos.' : "{$n} boletos enviados para registro no banco. Atualize a página em alguns segundos.");
    }

    public function cancelar(Request $request, Ordem $ordem, Boleto $boleto)
    {
        $this->conferir($ordem, $boleto);
        $request->validate(['motivo_boleto' => ['required', 'string', 'min:5', 'max:300']], [], ['motivo_boleto' => 'motivo']);
        $this->boletos->cancelar($boleto, $request->user(), $request->input('motivo_boleto'));

        return $this->voltar($ordem, 'Cancelamento do boleto pedido ao banco.');
    }

    public function enviar(Request $request, Ordem $ordem, Boleto $boleto)
    {
        $this->conferir($ordem, $boleto);
        $this->boletos->enviarAoCliente($boleto, $request->user());

        return $this->voltar($ordem, 'Boleto na fila de envio por WhatsApp. Acompanhe na aba Mensagens.');
    }

    public function pdf(Request $request, Ordem $ordem, Boleto $boleto)
    {
        $this->conferir($ordem, $boleto);
        abort_unless($request->user()->pode('cobrar') && $request->user()->acessaUnidade($ordem->unidade_id), 403);

        return self::resposta($this->boletos, $boleto);
    }

    public static function resposta(Boletos $boletos, Boleto $boleto)
    {
        try {
            $pdf = $boletos->pdf($boleto);
        } catch (\RuntimeException $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $e;
            }
            report($e);
            abort(503, 'O banco não respondeu agora. Tente baixar o boleto de novo em instantes.');
        }

        return response($pdf)->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'inline; filename="boleto-'.$boleto->seu_numero.'.pdf"')->header('Cache-Control', 'no-store');
    }

    /** Somente simulação, mesmas travas do Pix simulado. */
    public function simular(Request $request, Ordem $ordem, Boleto $boleto)
    {
        abort_unless(config('oficina.integracoes') === 'simulado' && config('oficina.pix.permite_simular_pagamento') && ! app()->isProduction() && $boleto->provedor === 'simulado', 404);
        $this->conferir($ordem, $boleto);
        abort_unless($request->user()->pode('cobrar') && $request->user()->acessaUnidade($ordem->unidade_id), 403);
        $valor = $request->input('valor_simulado');
        (new SimuladorBoleto)->simularPagamento((string) $boleto->codigo_solicitacao, blank($valor) ? null : $this->centavos($valor));
        SincronizarBoleto::dispatch($boleto->id);

        return $this->voltar($ordem, 'SIMULAÇÃO: pagamento fictício do boleto. Atualize em alguns segundos.');
    }

    private function conferir(Ordem $ordem, Boleto $boleto): void
    {
        abort_unless($boleto->ordem_id === $ordem->id, 404);
    }

    private function voltar(Ordem $ordem, string $mensagem)
    {
        return redirect(route('ordens.show', ['ordem' => $ordem, 'aba' => 'pagamentos']).'#boletos')->with('sucesso', $mensagem);
    }

    private function centavos(mixed $texto): int
    {
        try {
            return Dinheiro::deTexto((string) $texto);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['boleto' => 'Informe um valor válido. Exemplo: 150,00']);
        }
    }
}
