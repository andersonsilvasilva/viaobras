<?php

namespace App\Modules\Finance\Services;

use App\Models\AccountTransfer;
use App\Models\FinancialAccount;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Transferência entre contas da mesma empresa (8B): cria e cancela, sempre auditado. */
final class TransferService
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param array{from_account_id: int, to_account_id: int, amount: string, occurred_on?: ?string, description?: ?string} $data */
    public function create(array $data, User $actor): AccountTransfer
    {
        $from = FinancialAccount::query()->findOrFail($data['from_account_id']);
        $to = FinancialAccount::query()->findOrFail($data['to_account_id']);
        if ($from->is($to)) {
            throw new DomainRuleException('Escolha duas contas diferentes.');
        }
        if ($from->company_id !== $to->company_id) {
            throw new DomainRuleException('As duas contas precisam ser da mesma empresa.');
        }
        if ($from->status !== 'active' || $to->status !== 'active') {
            throw new DomainRuleException('As duas contas precisam estar ativas.');
        }
        $on = $data['occurred_on'] ?? LocalDay::today();
        if ($on > LocalDay::today()) {
            throw new DomainRuleException('A data da transferência não pode ser futura.');
        }

        return DB::transaction(function () use ($data, $from, $to, $on, $actor) {
            $transfer = new AccountTransfer;
            $transfer->forceFill([
                'company_id' => $from->company_id, 'from_account_id' => $from->id, 'to_account_id' => $to->id,
                'amount' => $data['amount'], 'occurred_on' => $on, 'description' => $data['description'] ?? null,
                'created_by' => $actor->getKey(),
            ])->save();
            $this->log(AuditEvent::FINANCE_TRANSFERRED, $transfer, $actor);

            return $transfer;
        });
    }

    public function cancel(AccountTransfer $transfer, string $reason, User $actor): AccountTransfer
    {
        return DB::transaction(function () use ($transfer, $reason, $actor) {
            $locked = AccountTransfer::query()->whereKey($transfer->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                throw new DomainRuleException('Esta transferência já foi cancelada.');
            }
            $locked->forceFill(['canceled_at' => now(), 'canceled_by' => $actor->getKey(), 'cancel_reason' => $reason])->save();
            $this->log(AuditEvent::FINANCE_TRANSFER_CANCELED, $locked, $actor);

            return $locked;
        });
    }

    private function log(string $event, AccountTransfer $transfer, User $actor): void
    {
        $this->audit->record($event, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
            entityType: $transfer->getMorphClass(), entityId: $transfer->getKey(), metadata: [
                'from_account_id' => $transfer->from_account_id, 'to_account_id' => $transfer->to_account_id, 'amount' => (string) $transfer->amount,
            ]);
    }
}
