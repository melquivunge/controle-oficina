{{-- Boletos da OS. Incluído por ordens._financeiro; requer $ordem, $u, $fin, $combinadoSit, $simulado. Regras em App\Services\Boletos. --}}
@php($boletos = \App\Models\Boleto::where('ordem_id', $ordem->id)->orderByDesc('id')->get())
@php($podeBoleto = $u->pode('cobrar') && $ordem->unidade->emite_boleto && $fin['saldo'] > 0 && in_array($ordem->status, \App\Enums\StatusOrdem::recebiveis(), true))
@if ($podeBoleto || $boletos->isNotEmpty())
@php($ativos = $boletos->whereIn('status', \App\Models\Boleto::ATIVOS))
@php($semBoleto = max(0, $fin['saldo'] - $ativos->sum('valor_centavos')))
<div class="form-section" id="boletos">
    <h2>Boletos</h2>
    @error('boleto')<p class="alert erro" role="alert">{{ $message }}</p>@enderror
    @error('motivo_boleto')<p class="alert erro" role="alert">{{ $message }}</p>@enderror
    @if ($ativos->sum('valor_centavos') > max(0, $fin['saldo']))
        <p class="notice">Os boletos em aberto somam mais que o saldo da OS. Cancele os que não valem mais, para o cliente não pagar em dobro.</p>
    @endif
    @foreach ($boletos as $b)
        <article class="versao">
            <header><strong>Boleto · {{ \App\Support\Dinheiro::formatar($b->valor_centavos) }} · vence {{ $b->vencimento->format('d/m/Y') }}</strong><span @class(['tag', 'off' => $b->vencido() || in_array($b->status, ['cancelado', 'expirado', 'falha', 'baixado']), 'extra' => in_array($b->status, ['criando', 'emitindo', 'cancelando'])])>{{ $b->rotuloStatus() }}</span></header>
            @if ($b->provedor === 'simulado')<p class="hint">Simulação: boleto sem valor, não registrado em banco.</p>@endif
            @if ($b->erro)<p class="hint">{{ in_array($b->status, \App\Models\Boleto::ATIVOS) ? 'O banco não respondeu na última tentativa; o sistema tenta de novo sozinho. ' : '' }}{{ $b->erro }}</p>@endif
            @if ($b->status === 'pago')
                <p class="hint">Recebido no banco: {{ \App\Support\Dinheiro::formatar((int) $b->recebido_centavos) }}@if ($b->recebido_centavos > $b->valor_centavos), com {{ \App\Support\Dinheiro::formatar($b->recebido_centavos - $b->valor_centavos) }} de acréscimo por atraso (não entra no valor da OS)@endif{{ $b->origem_recebimento === 'PIX' ? ' · pago pelo Pix do boleto' : '' }}.</p>
            @elseif ($b->status === 'cancelado' && $b->motivo_cancelamento)
                <p class="hint">Motivo: {{ $b->motivo_cancelamento }}</p>
            @endif
            @if ($b->status === 'aberto' && $u->pode('cobrar'))
                @if ($b->linha_digitavel)<p class="code-box">{{ $b->linha_digitavel }}</p>@endif
                <div class="inline-form">
                    <a class="button primary" href="{{ route('boletos.pdf', [$ordem, $b]) }}" target="_blank" rel="noopener">Abrir PDF</a>
                    <form method="POST" action="{{ route('boletos.enviar', [$ordem, $b]) }}">@csrf<button class="button" type="submit">Enviar por WhatsApp</button></form>
                </div>
            @endif
            @if (in_array($b->status, ['aberto', 'emitindo']) && $u->pode('cobrar'))
                <details><summary>Cancelar boleto</summary>
                    <form method="POST" action="{{ route('boletos.cancelar', [$ordem, $b]) }}">@csrf
                        @include('partials.campo', ['nome' => 'motivo_boleto', 'rotulo' => 'Motivo do cancelamento', 'id' => 'motivo-boleto-'.$b->id, 'obrigatorio' => true])
                        <button class="button" type="submit">Cancelar no banco</button></form>
                </details>
            @endif
            @if ($simulado && ! app()->isProduction() && $b->provedor === 'simulado' && $b->status === 'aberto' && $u->pode('cobrar'))
                <details><summary>Ambiente de simulação: simular pagamento do boleto</summary>
                    <form method="POST" action="{{ route('boletos.simular', [$ordem, $b]) }}" class="inline-form">@csrf
                        @include('partials.campo', ['nome' => 'valor_simulado', 'rotulo' => 'Valor pago (vazio = valor do boleto)', 'id' => 'valor-sim-boleto-'.$b->id])
                        <button class="button" type="submit">Simular pagamento (sem dinheiro real)</button></form>
                </details>
            @endif
        </article>
    @endforeach

    @if ($podeBoleto && $semBoleto > 0)
        @php($falta = \App\Services\Boletos::faltaNoCliente($ordem->cliente))
        @php($parcelasLivres = ($combinadoSit['parcelas'] ?? collect())->where('situacao', '!=', 'paga')->whereNotIn('id', $ativos->pluck('parcela_id')->filter()))
        @if ($falta)
            <p class="notice">Para emitir boleto, complete o cadastro do cliente. Falta: {{ implode(', ', $falta) }}. <a class="link" href="{{ route('clientes.show', $ordem->cliente) }}">Abrir cadastro</a></p>
        @elseif ($combinadoSit && ! $combinadoSit['desatualizado'])
            @if ($parcelasLivres->isNotEmpty())
                <form method="POST" action="{{ route('boletos.emitir', $ordem) }}">@csrf
                    <input type="hidden" name="por_parcela" value="1">
                    <fieldset><legend>Emitir boleto das parcelas combinadas</legend>
                        @foreach ($parcelasLivres as $p)
                            @php($passou = $p->situacao === 'vencida')
                            <p><label><input type="checkbox" name="parcelas[]" value="{{ $p->id }}" @checked(! $passou) @disabled($passou)> {{ $p->vencimento->format('d/m/Y') }} · {{ \App\Support\Dinheiro::formatar($p->emAbertoCentavos()) }}{{ $passou ? ' (vencida: ajuste a data no combinado)' : '' }}</label></p>
                        @endforeach
                    </fieldset>
                    <p class="hint">Multa de 2% e juros de 1% ao mês após o vencimento. O boleto também pode ser pago por Pix.</p>
                    <button class="button primary" type="submit">Emitir boletos</button>
                </form>
            @endif
        @else
            <form method="POST" action="{{ route('boletos.emitir', $ordem) }}">@csrf
                <div class="fields">
                    @include('partials.campo', ['nome' => 'valor_boleto', 'rotulo' => 'Valor do boleto', 'id' => 'valor-boleto', 'valorAtual' => \App\Support\Dinheiro::paraCampo($semBoleto), 'obrigatorio' => true, 'atributos' => ['inputmode' => 'decimal']])
                    @include('partials.campo', ['nome' => 'vencimento_boleto', 'rotulo' => 'Vencimento', 'id' => 'vencimento-boleto', 'tipo' => 'date', 'obrigatorio' => true, 'atributos' => ['min' => \App\Support\Fuso::exibir(now(), 'Y-m-d')]])
                </div>
                <p class="hint">Multa de 2% e juros de 1% ao mês após o vencimento. O boleto também pode ser pago por Pix.</p>
                <button class="button primary" type="submit">Emitir boleto</button>
            </form>
        @endif
    @endif
</div>
@endif
