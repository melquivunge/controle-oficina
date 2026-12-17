<?php

namespace App\Http\Controllers;

use App\Models\WhatsappNumero;

/** Página informativa: estado real das integrações, lido da configuração e dos números cadastrados. Nunca exibe segredos. */
class IntegracaoController extends Controller
{
    public function __invoke()
    {
        $simulado = config('oficina.integracoes') === 'simulado';

        return view('integracoes.index', [
            'simulado' => $simulado,
            'permiteSimularPix' => (bool) config('oficina.pix.permite_simular_pagamento'),
            'segredoPixDefinido' => filled(config('oficina.pix.webhook_segredo')), // só presença, nunca o valor
            'validadePix' => (int) config('oficina.pix.validade_minutos'),
            'fiscalIndisponivel' => (bool) config('oficina.fiscal.simular_indisponivel'),
            'fiscalModo' => config('oficina.fiscal.modo'),
            'boletoInter' => config('oficina.boleto.provedor') === 'inter',
            // Mesmo critério do envio (MensageiroDrope::paraUnidade): Drope ativo com token.
            'numerosDrope' => $simulado ? collect() : WhatsappNumero::with('unidade')->where('provedor', 'drope')->where('ativo', true)->get()
                ->filter(fn (WhatsappNumero $n) => $n->credencial('token') !== null)->values(),
            'tentativasMensagem' => (new \App\Jobs\EnviarMensagem(0))->tries,
        ]);
    }
}
