<?php

namespace App\Modules\Notifications\Console;

use App\Models\Notification;
use App\Models\Tenant;
use App\Modules\Notifications\Services\Notices;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Todo dia de manhã: resumo do Financeiro para quem o vê e limpeza dos avisos lidos há mais de 90 dias. */
class SendFinanceDueCommand extends Command
{
    protected $signature = 'viaobras:notifications:daily';

    protected $description = 'Cria o resumo diário do Financeiro e apaga avisos lidos antigos.';

    public function handle(Notices $notices, TenantContext $context): int
    {
        $created = 0;
        $purged = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($notices, $context, &$created, &$purged): void {
            if (! $tenant->allowsAccess()) {
                return;
            }
            $context->run($tenant, function () use ($notices, &$created, &$purged): void {
                $created += $notices->financeDue();
                $purged += Notification::query()->whereNotNull('read_at')->where('read_at', '<', now()->subDays(90))->delete();
            });
        });

        $this->info("{$created} aviso(s) criado(s); {$purged} antigo(s) apagado(s).");

        return self::SUCCESS;
    }
}
