<?php

namespace App\Services;

use App\Enums\StatusOrdem;
use App\Integracoes\Boleto\BoletoRecusado;
use App\Integracoes\Boleto\ProvedorBoleto;
use App\Jobs\SincronizarBoleto;
use App\Models\Boleto;
use App\Models\Cliente;
use App\Models\Orcamento;
use App\Models\Ordem;
use App\Models\Pagamento;
use App\Models\User;
use App\Support\Dinheiro;
use App\Support\Fuso;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Boleto com Pix do saldo da OS ou de parcelas do combinado. O pedido é gravado primeiro; a conversa com o banco
 * acontece fora da transação, na fila (sincronizar), e pode ser repetida sem emitir nem creditar em dobro.
 * A baixa vem sempre da consulta ao banco; o aviso (webhook) só adianta a consulta.
 */
class Boletos
{
    public const MINIMO_CENTAVOS = 250; // menor valor usado nos exemplos oficiais do Inter

    public function __construct(private ProvedorBoleto $banco, private Financeiro $financeiro) {}

    /** Quanto do saldo ainda não tem boleto ativo. */
    public function saldoSemBoleto(Ordem $ordem, ?int $saldo = null): int
    {
        $saldo ??= $this->financeiro->resumo($ordem)['saldo'];

        return max(0, $saldo - (int) Boleto::where('ordem_id', $ordem->id)->whereIn('status', Boleto::ATIVOS)->sum('valor_centavos'));
    }

    /** O que falta no cadastro do cliente para registrar boleto. @return list<string> */
    public static function faltaNoCliente(Cliente $c): array
    {
        $doc = preg_replace('/\D/', '', (string) $c->documento);

        return array_keys(array_filter([
            'CPF ou CNPJ' => ! in_array(strlen($doc), [11, 14], true), 'CEP' => ! preg_match('/^\d{8}$/', (string) $c->cep),
            'rua' => blank($c->logradouro), 'cidade' => blank($c->cidade), 'UF' => blank($c->uf),
        ]));
    }

    public function emitirSaldo(Ordem $ordem, User $ator, int $valorCentavos, string $vencimento): Boleto
    {
        return $this->emitir($ordem, $ator, fn () => [['parcela_id' => null, 'valor_centavos' => $valorCentavos, 'vencimento' => $vencimento]])[0];
    }

    /** @param  list<int>  $parcelaIds  parcelas do combinado vigente; valor e vencimento vêm do combinado, nunca da tela. @return list<Boleto> */
    public function emitirParcelas(Ordem $ordem, User $ator, array $parcelaIds): array
    {
        return $this->emitir($ordem, $ator, function (Ordem $o) use ($parcelaIds) {
            $parcelas = (app(Combinados::class)->situacao($o)['parcelas'] ?? collect())->whereIn('id', $parcelaIds)->where('situacao', '!=', 'paga');
            if ($parcelaIds === [] || $parcelas->count() !== count(array_unique($parcelaIds))) {
                throw ValidationException::withMessages(['boleto' => 'Escolha parcelas em aberto do combinado atual.']);
            }
            if (Boleto::whereIn('parcela_id', $parcelaIds)->whereIn('status', Boleto::ATIVOS)->exists()) {
                throw ValidationException::withMessages(['boleto' => 'Uma das parcelas já tem boleto em aberto.']);
            }

            return $parcelas->map(fn ($p) => ['parcela_id' => $p->id, 'valor_centavos' => $p->emAbertoCentavos(), 'vencimento' => $p->vencimento->format('Y-m-d')])->values()->all();
        });
    }

    /** @return list<Boleto> */
    private function emitir(Ordem $ordem, User $ator, callable $itens): array
    {
        $this->exigir($ator, $ordem);

        return DB::transaction(function () use ($ordem, $ator, $itens) {
            $o = Ordem::lockForUpdate()->with('cliente', 'unidade')->findOrFail($ordem->id);
            $recusar = fn (string $m) => throw ValidationException::withMessages(['boleto' => $m]);
            $orc = Orcamento::where('ordem_id', $o->id)->where('status', 'aprovado')->first();
            if (! $orc || ! in_array($o->status, StatusOrdem::recebiveis(), true)) {
                $recusar('Só é possível emitir boleto de ordem com orçamento aprovado e não cancelada.');
            }
            if (! $o->unidade->emite_boleto) {
                $recusar('A emissão de boleto não está liberada para esta unidade. Peça ao proprietário.');
            }
            if ($falta = self::faltaNoCliente($o->cliente)) {
                $recusar('Complete o cadastro do cliente para emitir boleto. Falta: '.implode(', ', $falta).'.');
            }
            $itens = $itens($o);
            $hoje = Fuso::exibir(now(), 'Y-m-d');
            foreach ($itens as $i) {
                $data = \DateTimeImmutable::createFromFormat('!Y-m-d', $i['vencimento']);
                if (! $data || $data->format('Y-m-d') !== $i['vencimento'] || $i['vencimento'] < $hoje || $i['vencimento'] > now()->addYears(2)->format('Y-m-d')) {
                    $recusar('O vencimento do boleto deve ser hoje ou uma data futura (até 2 anos).');
                }
                if ($i['valor_centavos'] < self::MINIMO_CENTAVOS) {
                    $recusar('O valor mínimo do boleto é '.Dinheiro::formatar(self::MINIMO_CENTAVOS).'.');
                }
            }
            $disponivel = $this->saldoSemBoleto($o);
            if (array_sum(array_column($itens, 'valor_centavos')) > $disponivel) {
                $recusar('O valor passa do saldo ainda sem boleto ('.Dinheiro::formatar($disponivel).').');
            }
            $pagador = $this->pagador($o->cliente);

            return array_map(function (array $i) use ($o, $orc, $ator, $pagador) {
                $b = Boleto::create($i + ['ordem_id' => $o->id, 'unidade_id' => $o->unidade_id, 'orcamento_id' => $orc->id, 'provedor' => $this->banco->nome(),
                    'multa_percentual' => config('oficina.boleto.multa_percentual'), 'juros_mensal_percentual' => config('oficina.boleto.juros_mensal_percentual'),
                    'status' => 'criando', 'pagador' => $pagador, 'criado_por' => $ator->id]);
                $b->update(['seu_numero' => config('oficina.boleto.prefixo').$b->id]);
                Auditoria::registrar('boleto_solicitado', $o, depois: ['boleto_id' => $b->id, 'valor_centavos' => $b->valor_centavos, 'vencimento' => $i['vencimento'], 'parcela_id' => $i['parcela_id']], ator: $ator);
                SincronizarBoleto::dispatch($b->id)->afterCommit();

                return $b;
            }, $itens);
        });
    }

    public function cancelar(Boleto $boleto, User $ator, string $motivo): void
    {
        $this->exigir($ator, $boleto->ordem);
        DB::transaction(function () use ($boleto, $ator, $motivo) {
            $b = Boleto::lockForUpdate()->findOrFail($boleto->id);
            if (! in_array($b->status, ['emitindo', 'aberto'], true)) {
                throw ValidationException::withMessages(['boleto' => $b->status === 'criando' ? 'O boleto ainda está sendo registrado no banco. Aguarde um instante.' : 'Este boleto não está em aberto.']);
            }
            $this->marcarCancelamento($b, $motivo, $ator);
        });
    }

    /** Nova versão aprovada ou ordem cancelada: os boletos em aberto deixam de valer. Chamar dentro da transação do fato. */
    public function cancelarDaOrdem(int $ordemId, string $motivo, ?User $ator = null): void
    {
        foreach (Boleto::where('ordem_id', $ordemId)->whereIn('status', ['criando', 'emitindo', 'aberto'])->lockForUpdate()->get() as $b) {
            $this->marcarCancelamento($b, $motivo, $ator);
        }
    }

    private function marcarCancelamento(Boleto $b, string $motivo, ?User $ator): void
    {
        $b->update(['status' => 'cancelando', 'motivo_cancelamento' => mb_substr($motivo, 0, 300), 'erro' => null]);
        Auditoria::registrar('boleto_cancelamento_solicitado', $b->ordem, depois: ['boleto_id' => $b->id, 'valor_centavos' => $b->valor_centavos], motivo: $motivo, ator: $ator, atorTipo: $ator ? 'usuario' : 'sistema');
        SincronizarBoleto::dispatch($b->id)->afterCommit();
    }

    /** Próximo passo do boleto no banco. Um processo por vez; falha de comunicação mantém o estado e a varredura tenta de novo. */
    public function sincronizar(int $boletoId): string
    {
        $trava = Cache::lock("boleto-{$boletoId}", 180);
        if (! $trava->get()) {
            return 'em_andamento';
        }
        try {
            $b = Boleto::findOrFail($boletoId);
            if ($b->provedor !== $this->banco->nome()) {
                return 'outro_provedor'; // boleto de simulação nunca chega ao banco real, nem o contrário
            }
            if (in_array($b->status, ['criando', 'cancelando'], true) && ! $b->codigo_solicitacao && ! $this->registrar($b)) {
                return $b->fresh()->status;
            }
            if (! $b->codigo_solicitacao) {
                return $b->status;
            }
            $r = $this->aplicar($b->id, $this->banco->consultar($b->codigo_solicitacao));
            if ($r === 'cancelando') { // ainda em aberto no banco: pede o cancelamento e confere
                $this->banco->cancelar($b->codigo_solicitacao, (string) $b->motivo_cancelamento);
                $r = $this->aplicar($b->id, $this->banco->consultar($b->codigo_solicitacao));
            }

            return $r;
        } catch (\Throwable $e) {
            Boleto::whereKey($boletoId)->update(['erro' => mb_substr($e->getMessage(), 0, 500), 'consultado_em' => now()]);
            throw $e;
        } finally {
            $trava->release();
        }
    }

    /** Registra no banco. Depois de uma tentativa sem resposta, procura antes de emitir. @return bool se há cobrança no banco */
    private function registrar(Boleto $b): bool
    {
        $repetida = $b->tentativas > 0;
        $b->increment('tentativas');
        $codigo = $repetida ? $this->banco->buscar($b) : null;
        if (! $codigo && $b->status === 'cancelando') {
            $this->encerrar($b, 'cancelado', 'boleto_cancelado', null);

            return false;
        }
        if (! $codigo) {
            try {
                $codigo = $this->banco->emitir($b);
            } catch (BoletoRecusado $e) {
                $this->encerrar($b, 'falha', 'boleto_falhou', $e->getMessage());

                return false;
            }
        }
        // Só o código: o cancelamento pode ter sido pedido enquanto o banco respondia.
        Boleto::whereKey($b->id)->update(['codigo_solicitacao' => $codigo, 'erro' => null]);
        Boleto::whereKey($b->id)->where('status', 'criando')->update(['status' => 'emitindo']);
        $b->refresh();

        return true;
    }

    private function encerrar(Boleto $b, string $status, string $acao, ?string $erro): void
    {
        $b->update(['status' => $status, 'erro' => $erro === null ? null : mb_substr($erro, 0, 500)]);
        Auditoria::registrar($acao, $b->ordem()->first(), depois: ['boleto_id' => $b->id, 'valor_centavos' => $b->valor_centavos], motivo: $erro === null ? null : mb_substr($erro, 0, 200), atorTipo: 'sistema');
    }

    /** Aplica o estado do banco sob lock. Idempotente: o pagamento é único por cobrança. */
    private function aplicar(int $boletoId, array $e): string
    {
        return DB::transaction(function () use ($boletoId, $e) {
            $ordem = Ordem::lockForUpdate()->findOrFail(Boleto::whereKey($boletoId)->value('ordem_id')); // mesma ordem de locks da emissão
            $b = Boleto::lockForUpdate()->findOrFail($boletoId);
            if ($e['seu_numero'] !== $b->seu_numero) {
                throw new \RuntimeException('O banco devolveu uma cobrança diferente da consultada; nada foi alterado.');
            }
            $b->fill(array_filter(['nosso_numero' => $e['nosso_numero'], 'linha_digitavel' => $e['linha_digitavel'], 'codigo_barras' => $e['codigo_barras'], 'copia_e_cola' => $e['copia_e_cola']]))
                ->fill(['consultado_em' => now(), 'erro' => null])->save();
            if ($b->status === 'pago') {
                return 'pago';
            }
            switch ($e['situacao']) {
                case 'RECEBIDO':
                    $this->creditar($ordem, $b, $e);
                    break;
                case 'A_RECEBER': case 'ATRASADO': case 'PROTESTO':
                    if ($b->status === 'emitindo') {
                        $b->update(['status' => 'aberto']);
                        Auditoria::registrar('boleto_emitido', $ordem, depois: ['boleto_id' => $b->id, 'valor_centavos' => $b->valor_centavos], atorTipo: 'sistema');
                    }
                    break;
                case 'CANCELADO': case 'EXPIRADO': case 'MARCADO_RECEBIDO': case 'FALHA_EMISSAO':
                    [$status, $acao, $erro] = ['CANCELADO' => ['cancelado', 'boleto_cancelado', null], 'EXPIRADO' => ['expirado', 'boleto_expirado', null],
                        'MARCADO_RECEBIDO' => ['baixado', 'boleto_baixado', 'Marcado como recebido no app do Inter: o valor não entrou pelo boleto. Se o cliente pagou, registre o recebimento na OS.'],
                        'FALHA_EMISSAO' => ['falha', 'boleto_falhou', 'O Inter não conseguiu registrar o boleto.']][$e['situacao']];
                    if ($b->status !== $status) {
                        $this->encerrar($b, $status, $acao, $erro);
                    }
                    break;
                default: // EM_PROCESSAMENTO ou situação nova: aguarda a próxima consulta
            }

            return $b->status;
        });
    }

    private function creditar(Ordem $ordem, Boleto $b, array $e): void
    {
        $recebido = (int) $e['recebido_centavos'];
        if ($recebido <= 0) {
            throw new \RuntimeException('O Inter informou pagamento sem o valor recebido; aguardando nova consulta.');
        }
        // Multa e juros não quitam serviço: a OS recebe o valor do boleto e o acréscimo fica registrado no boleto.
        $acrescimo = max(0, $recebido - $b->valor_centavos);
        $diaPago = CarbonImmutable::parse($e['data'] ?: Fuso::exibir(now(), 'Y-m-d'), Fuso::LOCAL)->startOfDay();
        $atraso = max(0, (int) CarbonImmutable::parse($b->vencimento->format('Y-m-d'), Fuso::LOCAL)->diffInDays($diaPago)); // negativo = adiantado
        $maximo = $atraso ? (int) ceil($b->valor_centavos * ((float) $b->multa_percentual + (float) $b->juros_mensal_percentual * $atraso / 30) / 100) + 5 : 0;
        $principal = $recebido - $acrescimo;
        $problemas = array_keys(array_filter([
            'valor pago menor que o do boleto' => $recebido < $b->valor_centavos,
            'acréscimo de '.Dinheiro::formatar($acrescimo).' acima da multa e dos juros previstos' => $acrescimo > $maximo,
            'pagamento de boleto '.mb_strtolower($b->rotuloStatus()) => ! in_array($b->status, ['criando', 'emitindo', 'aberto'], true),
            'pagamento excede o saldo' => $principal > $this->financeiro->resumo($ordem)['saldo'],
        ]));
        $p = Pagamento::create(['ordem_id' => $ordem->id, 'unidade_id' => $b->unidade_id, 'boleto_id' => $b->id, 'meio' => 'boleto', 'valor_centavos' => $principal,
            'status' => $problemas ? 'em_revisao' : 'confirmado', 'motivo_revisao' => $problemas ? implode('; ', $problemas) : null, 'id_provedor' => 'boleto:'.$b->codigo_solicitacao,
            'recebido_em' => $diaPago->isSameDay(now(Fuso::LOCAL)) ? now() : $diaPago->setTime(12, 0)->utc()]); // o banco informa só o dia
        $b->update(['status' => 'pago', 'recebido_centavos' => $recebido, 'origem_recebimento' => $e['origem']]);
        Auditoria::registrar($problemas ? 'boleto_em_revisao' : 'boleto_pago', $ordem, depois: ['boleto_id' => $b->id, 'pagamento_id' => $p->id, 'valor_centavos' => $principal, 'acrescimo_centavos' => $acrescimo],
            motivo: $problemas ? implode('; ', $problemas) : null, atorTipo: 'sistema');
    }

    /** Envia ao cliente, pelo WhatsApp, o link do portal com PDF, linha digitável e Pix. */
    public function enviarAoCliente(Boleto $boleto, User $ator): void
    {
        $this->exigir($ator, $boleto->ordem);
        if ($boleto->status !== 'aberto') {
            throw ValidationException::withMessages(['boleto' => 'Só é possível enviar boleto em aberto.']);
        }
        DB::transaction(fn () => app(Mensagens::class)->enfileirarBoleto($boleto, app(Orcamentos::class)->novoLink($boleto->ordem, $ator)));
    }

    public function pdf(Boleto $boleto): string
    {
        abort_unless($boleto->codigo_solicitacao && $boleto->status === 'aberto' && $boleto->provedor === $this->banco->nome(), 404);

        return $this->banco->pdf($boleto);
    }

    private function exigir(User $ator, Ordem $ordem): void
    {
        if (! $ator->pode('cobrar') || ! $ator->acessaUnidade($ordem->unidade_id)) {
            throw new AuthorizationException('Ação não permitida para esta ordem.');
        }
    }

    private function pagador(Cliente $c): array
    {
        $doc = preg_replace('/\D/', '', (string) $c->documento);
        $tel = preg_replace('/\D/', '', (string) $c->telefone);

        return array_filter(['cpfCnpj' => $doc, 'tipoPessoa' => strlen($doc) === 14 ? 'JURIDICA' : 'FISICA', 'nome' => mb_substr($c->nome, 0, 100),
            'endereco' => mb_substr((string) $c->logradouro, 0, 90), 'numero' => mb_substr((string) $c->numero, 0, 10), 'complemento' => mb_substr((string) $c->complemento, 0, 30),
            'bairro' => mb_substr((string) $c->bairro, 0, 60), 'cidade' => mb_substr((string) $c->cidade, 0, 60), 'uf' => mb_strtoupper((string) $c->uf), 'cep' => $c->cep,
            'email' => mb_strlen((string) $c->email) <= 50 ? $c->email : null]
            + (in_array(strlen($tel), [10, 11], true) ? ['ddd' => substr($tel, 0, 2), 'telefone' => substr($tel, 2)] : []), fn ($v) => filled($v));
    }
}
