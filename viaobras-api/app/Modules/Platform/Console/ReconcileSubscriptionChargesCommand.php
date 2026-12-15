<?php

namespace App\Modules\Platform\Console;

use App\Models\SubscriptionCharge;
use App\Models\SubscriptionInvoice;
use App\Modules\Platform\Services\Billing\ChargeService;
use App\Modules\Platform\Services\Billing\MercadoPagoClient;
use App\Modules\Platform\Services\Billing\PaymentProviderSettings;
use App\Modules\Platform\Services\Billing\SettlementService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Console\Command;

/**
 * Rotina diária: (1) envia as cobranças novas por e-mail; (2) confere no Mercado Pago as cobranças em aberto que têm
 * PIX ou link, caso o aviso não tenha chegado; (3) marca como vencidos os PIX e links que passaram da validade.
 */
class ReconcileSubscriptionChargesCommand extends Command
{
    protected $signature = 'viaobras:subscriptions:reconcile';

    protected $description = 'Envia as cobranças novas, confere os pagamentos no Mercado Pago e marca os PIX/links vencidos.';

    public function handle(PaymentProviderSettings $provider, MercadoPagoClient $client, SettlementService $settlement, ChargeService $charges): int
    {
        $sent = $charges->sendPending();
        $found = 0;

        $token = $provider->token();
        if ($token !== null) {
            SubscriptionInvoice::query()->where('status', 'pending')->whereHas('charges')->orderBy('id')->each(function (SubscriptionInvoice $invoice) use ($client, $settlement, $token, &$found): void {
                try {
                    foreach (array_reverse($client->searchByReference($token, $invoice->uuid)) as $payment) {
                        $found += $settlement->settle($payment) === SettlementService::REGISTERED ? 1 : 0;
                    }
                } catch (ApiException $e) {
                    $this->warn("Cobrança {$invoice->uuid}: {$e->errorCode}");
                }
            });
        }

        $expired = SubscriptionCharge::query()->where('status', 'pending')->where('expires_at', '<', now())->update(['status' => 'expired']);
        $this->info("{$sent} cobrança(s) enviada(s); {$found} baixa(s) automática(s) encontrada(s); {$expired} PIX/link vencido(s).");

        return self::SUCCESS;
    }
}
