<?php

namespace App\Jobs;

use App\Services\Boletos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Leva o boleto ao próximo passo no banco. Falhou: a varredura (oficina:conciliar-boletos) tenta de novo. */
class SincronizarBoleto implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 170; // menor que a trava do boleto

    public function __construct(public int $boletoId) {}

    public function handle(Boletos $boletos): void
    {
        $r = $boletos->sincronizar($this->boletoId);
        // O registro no Inter é assíncrono: volta em seguida para buscar linha digitável e Pix.
        if ($r === 'emitindo' && config('queue.default') !== 'sync') {
            self::dispatch($this->boletoId)->delay(now()->addSeconds(10));
        }
    }
}
