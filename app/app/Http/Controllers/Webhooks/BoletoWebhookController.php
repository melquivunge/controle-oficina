<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\SincronizarBoleto;
use App\Models\Boleto;
use App\Models\IntegrationEvent;
use Illuminate\Http\Request;

/**
 * Aviso do Inter (lista de cobranças que mudaram). O endereço secreto autentica quem chama; mesmo assim nada do corpo
 * vira pagamento: ele só aciona a consulta ao banco, de onde vêm situação e valor.
 */
class BoletoWebhookController extends Controller
{
    /** Derivado da APP_KEY: estável por ambiente e sem mais um segredo para guardar. */
    public static function segredo(): string
    {
        return hash_hmac('sha256', 'webhook-boleto-inter', (string) config('app.key'));
    }

    public function __invoke(Request $request, string $segredo)
    {
        abort_unless(hash_equals(self::segredo(), $segredo), 404);
        $itens = $request->json()->all();
        $itens = array_is_list($itens) ? $itens : [$itens];
        foreach (array_slice($itens, 0, 200) as $i) {
            $codigo = is_array($i) && is_string($i['codigoSolicitacao'] ?? null) ? $i['codigoSolicitacao'] : null;
            $id = $codigo ? Boleto::where('codigo_solicitacao', $codigo)->value('id') : null;
            if (! $id) {
                continue; // cobrança emitida fora do sistema
            }
            $texto = fn (string $c) => mb_substr(is_scalar($i[$c] ?? null) ? (string) $i[$c] : '', 0, 40);
            IntegrationEvent::firstOrCreate(['provedor' => 'inter', 'evento_id' => hash('sha256', $codigo.'|'.$texto('situacao').'|'.$texto('dataHoraSituacao'))],
                ['tipo' => 'boleto', 'payload' => ['codigoSolicitacao' => $codigo, 'situacao' => $texto('situacao')], 'recebido_em' => now(), 'processado_em' => now(), 'resultado' => 'consulta_acionada']);
            SincronizarBoleto::dispatch($id); // repetido é inofensivo: a consulta é idempotente
        }

        return response()->noContent(200);
    }
}
