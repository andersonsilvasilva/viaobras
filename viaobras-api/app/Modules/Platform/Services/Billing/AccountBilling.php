<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;

/**
 * Situação de cobrança de UMA organização, vista por ela mesma: "em dia", "em atraso" (aviso no sistema desde o dia
 * seguinte ao vencimento) ou "somente consulta" (passou a tolerância). Organização sem assinatura ativa — como a
 * HighTech — nunca é avisada nem bloqueada. Pagar libera na hora: nada é guardado, a situação é calculada a cada vez.
 */
final class AccountBilling
{
    public const OK = 'ok';

    public const OVERDUE = 'overdue';

    public const READ_ONLY = 'read_only';

    /**
     * @return array{state: string, overdue_days: int, oldest_due_on: ?string, last_normal_day: ?string, grace_days: int}
     */
    public static function state(int $organizationId): array
    {
        $grace = (int) config('viaobras.billing.grace_days');
        $today = SubscriptionService::today();

        $oldest = SubscriptionInvoice::query()
            ->whereHas('subscription', fn ($q) => $q->where('organization_id', $organizationId)->where('status', 'active'))
            ->where('status', 'pending')->where('due_on', '<', $today->toDateString())
            ->min('due_on');

        if ($oldest === null) {
            return ['state' => self::OK, 'overdue_days' => 0, 'oldest_due_on' => null, 'last_normal_day' => null, 'grace_days' => $grace];
        }

        $due = CarbonImmutable::parse($oldest, 'America/Sao_Paulo')->startOfDay();
        $days = (int) $due->diffInDays($today);
        $lastNormalDay = $due->addDays($grace);

        return [
            'state' => $days > $grace ? self::READ_ONLY : self::OVERDUE,
            'overdue_days' => $days,
            'oldest_due_on' => $due->toDateString(),
            'last_normal_day' => $lastNormalDay->toDateString(),
            'grace_days' => $grace,
        ];
    }

    public static function isReadOnly(int $organizationId): bool
    {
        return self::state($organizationId)['state'] === self::READ_ONLY;
    }
}
