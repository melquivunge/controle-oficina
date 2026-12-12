<?php

namespace App\Console\Commands;

use App\Http\Controllers\Webhooks\BoletoWebhookController;
use App\Integracoes\Boleto\InterBoleto;
use App\Integracoes\Boleto\ProvedorBoleto;
use Illuminate\Console\Command;

class WebhookBoleto extends Command
{
    protected $signature = 'oficina:boleto-webhook';

    protected $description = 'Cadastra no Inter o endereço deste ambiente para avisos de pagamento de boleto (substitui o anterior).';

    public function handle(ProvedorBoleto $banco): int
    {
        if (! $banco instanceof InterBoleto || ! str_starts_with((string) config('app.url'), 'https://')) {
            $this->error('Exige OFICINA_BOLETO=inter e APP_URL com https.');

            return self::FAILURE;
        }
        $banco->registrarWebhook(rtrim(config('app.url'), '/').'/webhooks/boleto/inter/'.BoletoWebhookController::segredo());
        $this->info('Endereço de avisos cadastrado no Inter.');

        return self::SUCCESS;
    }
}
