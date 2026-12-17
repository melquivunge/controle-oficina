@extends('layouts.app', ['titulo' => 'Integrações'])
@section('conteudo')
    <div class="page-head"><div><h1>Integrações</h1><p class="subtitle">@if ($simulado)Modo simulado: nenhum pagamento, mensagem ou documento fiscal real sai do sistema.@else Modo real: cada cartão mostra o que está ligado neste servidor.@endif</p></div></div>
    @php($sim = ['extra', 'Simulado'])
    @php($off = ['off', 'Real indisponível'])
    <div class="cartoes-integracao">
        <article class="cartao-integracao">
            @php($tag = $simulado ? $sim : $off)
            <header><h2>Pix</h2><span class="tag {{ $tag[0] }}">{{ $tag[1] }}</span></header>
            <ul>
                <li>Cobranças com validade de {{ $validadePix }} minutos, confirmadas só pelo retorno do provedor (webhook com assinatura e deduplicação por evento).</li>
                <li>Não existe botão para marcar Pix como pago.@if ($permiteSimularPix) Botão “simular pagamento” habilitado neste ambiente de teste.@endif</li>
                <li>Segredo do webhook: {{ $segredoPixDefinido ? 'definido no servidor' : 'não definido' }}.</li>
                @if ($boletoInter)<li>O boleto do Banco Inter já sai com Pix (QR Code no PDF).</li>@endif
            </ul>
            @unless ($simulado)<h3>Pix avulso</h3><p class="hint">Cobrança Pix sem boleto ainda não tem banco ligado.</p>@endunless
        </article>
        <article class="cartao-integracao">
            @php($tag = $simulado ? $sim : ($boletoInter ? ['pv-ok', 'Banco Inter'] : $off))
            <header><h2>Boleto</h2><span class="tag {{ $tag[0] }}">{{ $tag[1] }}</span></header>
            <ul>
                <li>Emitido pela ordem (saldo ou parcela do combinado), com Pix, multa e juros; baixa automática quando o banco confirma.</li>
                <li>Cada unidade é liberada em Configurações → Contas de recebimento.</li>
            </ul>
        </article>
        <article class="cartao-integracao">
            @php($tag = $simulado ? $sim : ($numerosDrope->isNotEmpty() ? ['pv-ok', 'Ligado pelo Drope'] : $off))
            <header><h2>Mensagens (WhatsApp)</h2><span class="tag {{ $tag[0] }}">{{ $tag[1] }}</span></header>
            <ul>
                <li>Fila persistente com até {{ $tentativasMensagem }} tentativas por mensagem; falhas aparecem em <a href="{{ route('pendencias.index', ['aba' => 'mensagens']) }}">Pendências e mensagens</a>.</li>
                <li>“Enviada” significa aceita pelo provedor, não lida pelo cliente.</li>
                @if ($simulado)<li>Mensagens são SIMULADAS e nunca enviadas a ninguém.</li>@endif
                @foreach ($numerosDrope as $n)<li>{{ $n->nome }} ({{ $n->unidade?->nome ?? 'central' }}).</li>@endforeach
            </ul>
            @if (! $simulado)<p class="hint">Se o Drope ficar sem pagamento ou o celular desconectar, as mensagens falham e aparecem em Pendências. Números em <a href="{{ route('whatsapp.numeros.index') }}">Números de WhatsApp</a>.</p>@endif
        </article>
        <article class="cartao-integracao">
            @php($tag = match (true) { $fiscalModo === 'producao' => ['pv-ok', 'Ligado em produção'], $fiscalModo === 'homologacao' => ['extra', 'Homologação — sem validade fiscal'], $simulado => ['extra', 'Simulado — sem validade fiscal'], default => $off })
            <header><h2>Fiscal (NFS-e / NF-e)</h2><span class="tag {{ $tag[0] }}">{{ $tag[1] }}</span></header>
            <ul>
                <li>Emissão só quando solicitada na ordem ou na nota avulsa; não é automática após o pagamento.</li>
                <li>Itens de serviço saem na NFS-e; itens de produto, na NF-e.</li>
                <li>Situações acompanhadas: pendente, processando, autorizado, rejeitado e cancelado.</li>
                @if ($simulado && $fiscalIndisponivel)<li>Simulação de indisponibilidade do emissor ligada.</li>@endif
            </ul>
        </article>
    </div>
@endsection
