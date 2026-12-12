<?php

namespace App\Console\Commands;

use App\Models\Boleto;
use App\Services\Boletos;
use Illuminate\Console\Command;

/** Recupera avisos perdidos e conclui emissões/cancelamentos interrompidos. Abertos: no máximo uma consulta por hora. */
class ConciliarBoletos extends Command
{
    protected $signature = 'oficina:conciliar-boletos';

    protected $description = 'Consulta no banco os boletos em aberto, em emissão ou em cancelamento.';

    public function handle(Boletos $boletos): int
    {
        // ponytail: 60 por rodada (5 min) cobre ~700 boletos abertos por hora; acima disso, aumentar o lote.
        $ids = Boleto::where(fn ($q) => $q->whereIn('status', ['criando', 'emitindo', 'cancelando'])->where('updated_at', '<', now()->subMinute()))
            ->orWhere(fn ($q) => $q->where('status', 'aberto')->where(fn ($q) => $q->whereNull('consultado_em')->orWhere('consultado_em', '<', now()->subHour())))
            // Encerrado há pouco: um pagamento feito no último instante ainda precisa aparecer para revisão.
            ->orWhere(fn ($q) => $q->whereIn('status', ['cancelado', 'expirado'])->whereNotNull('codigo_solicitacao')->where('updated_at', '>', now()->subDays(3))->where('consultado_em', '<', now()->subHours(6)))
            ->orderByRaw('consultado_em NULLS FIRST')->limit(60)->pluck('id');
        $res = [];
        foreach ($ids as $id) {
            try {
                $res[] = $boletos->sincronizar($id);
            } catch (\Throwable $e) {
                report($e);
                $res[] = 'erro';
            }
        }
        $this->info('boletos: '.json_encode(array_count_values($res)));

        return self::SUCCESS;
    }
}
