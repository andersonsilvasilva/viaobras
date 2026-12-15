<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Services\Billing\SubscriptionService;
use Illuminate\Console\Command;

/** Emite as cobranças que já entraram na antecedência de emissão (agendado todo dia). Nunca duplica. */
class IssueSubscriptionInvoicesCommand extends Command
{
    protected $signature = 'viaobras:subscriptions:issue';

    protected $description = 'Emite as cobranças das assinaturas que vencem nos próximos dias.';

    public function handle(SubscriptionService $service): int
    {
        $this->info($service->issueDue().' cobrança(s) emitida(s).');

        return self::SUCCESS;
    }
}
