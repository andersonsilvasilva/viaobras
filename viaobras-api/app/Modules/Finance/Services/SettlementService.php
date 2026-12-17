<?php

namespace App\Modules\Finance\Services;

use App\Models\AccountPayable;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Baixa (pagamento ou recebimento) e estorno (D-F06/D-F07/D-F08). ÚNICO lugar que cria movimentações e altera os
 * totais pagos do título, sempre com o título travado e na mesma transação da auditoria.
 */
final class SettlementService
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * @param  array{account_id: int, amount: string, interest?: ?string, penalty?: ?string, discount?: ?string, occurred_on?: ?string, method?: ?string, payment_method_id?: ?int, destination?: ?string}  $data
     */
    public function settle(AccountTitle $title, array $data, User $actor): FinancialTransaction
    {
        return DB::transaction(function () use ($title, $data, $actor) {
            $title = $this->lock($title);
            if (! in_array($title->status, AccountTitle::OPEN_STATUSES, true)) {
                throw new DomainRuleException('Este título não está em aberto.');
            }

            $account = FinancialAccount::query()->findOrFail($data['account_id']);
            if ($account->status !== 'active' || (int) $account->company_id !== (int) $title->company_id) {
                throw new DomainRuleException('Escolha uma conta ativa da mesma empresa do título.');
            }

            $on = $data['occurred_on'] ?? LocalDay::today();
            if ($on > LocalDay::today()) {
                throw new DomainRuleException('A data da baixa não pode ser futura.');
            }

            $values = [
                'amount' => Dec::round((string) $data['amount']),
                'interest' => Dec::round((string) ($data['interest'] ?? '0')),
                'penalty' => Dec::round((string) ($data['penalty'] ?? '0')),
                'discount' => Dec::round((string) ($data['discount'] ?? '0')),
            ];
            $remaining = Dec::sub(Dec::add($title->balance(), $values['interest'], $values['penalty']),
                Dec::add($values['discount'], $values['amount']));
            if (Dec::cmp($remaining, '0') === -1) {
                throw new DomainRuleException('O valor e o desconto passam do que falta neste título.');
            }

            $payable = $title instanceof AccountPayable;
            $method = isset($data['payment_method_id']) ? PaymentMethod::query()->find($data['payment_method_id']) : null;
            if ($method?->status === 'inactive') {
                throw new DomainRuleException('Esta forma de pagamento está inativa.');
            }
            $transaction = $this->record([
                'company_id' => $title->company_id,
                'account_id' => $account->id,
                'kind' => $payable ? 'payment' : 'receipt',
                'direction' => $payable ? 'out' : 'in',
                $title->transactionColumn() => $title->id,
                'method' => $method?->kind ?? $data['method'] ?? null,
                'payment_method_id' => $method?->id,
                'destination' => $data['destination'] ?? null,
                'occurred_on' => $on,
                ...$values,
            ], $actor);

            $this->apply($title, $values, 1);
            $this->log(AuditEvent::FINANCE_SETTLED, $title, $transaction, $actor);

            return $transaction;
        });
    }

    public function reverse(FinancialTransaction $transaction, string $reason, User $actor): FinancialTransaction
    {
        return DB::transaction(function () use ($transaction, $reason, $actor) {
            $title = $this->lock($transaction->payable ?? $transaction->receivable);
            if ($transaction->kind === 'reversal') {
                throw new DomainRuleException('Um estorno não pode ser estornado: faça uma nova baixa.');
            }
            if ($transaction->reversal()->exists()) {
                throw new DomainRuleException('Esta baixa já foi estornada.');
            }

            $values = [
                'amount' => (string) $transaction->amount, 'interest' => (string) $transaction->interest,
                'penalty' => (string) $transaction->penalty, 'discount' => (string) $transaction->discount,
            ];
            $reversal = $this->record([
                'company_id' => $transaction->company_id,
                'account_id' => $transaction->account_id,
                'kind' => 'reversal',
                'direction' => $transaction->direction === 'in' ? 'out' : 'in',
                $title->transactionColumn() => $title->id,
                'method' => $transaction->method,
                'destination' => $transaction->destination,
                'occurred_on' => LocalDay::today(),
                'reverses_id' => $transaction->id,
                'reason' => $reason,
                ...$values,
            ], $actor);

            $this->apply($title, $values, -1);
            $this->log(AuditEvent::FINANCE_REVERSED, $title, $reversal, $actor);

            return $reversal;
        });
    }

    private function lock(AccountTitle $title): AccountTitle
    {
        return $title::query()->whereKey($title->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @param array<string, mixed> $data */
    private function record(array $data, User $actor): FinancialTransaction
    {
        $transaction = new FinancialTransaction;
        $transaction->forceFill([...$data, 'created_by' => $actor->getKey()])->save();

        return $transaction;
    }

    /** @param array{amount: string, interest: string, penalty: string, discount: string} $values */
    private function apply(AccountTitle $title, array $values, int $sign): void
    {
        $move = fn (string $current, string $value) => Dec::round($sign === 1 ? Dec::add($current, $value) : Dec::sub($current, $value));
        $title->forceFill([
            'amount_paid' => $move((string) $title->amount_paid, $values['amount']),
            'interest' => $move((string) $title->interest, $values['interest']),
            'penalty' => $move((string) $title->penalty, $values['penalty']),
            'discount' => $move((string) $title->discount, $values['discount']),
        ]);

        $nothingMoved = Dec::cmp((string) $title->amount_paid, '0') === 0 && Dec::cmp((string) $title->discount, '0') === 0;
        $title->status = Dec::cmp($title->balance(), '0') === 0 ? 'paid' : ($nothingMoved ? 'open' : 'partial');
        $title->save();
    }

    private function log(string $event, AccountTitle $title, FinancialTransaction $transaction, User $actor): void
    {
        $this->audit->record($event, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
            entityType: $title->getMorphClass(), entityId: $title->getKey(), metadata: [
                'transaction' => $transaction->uuid, 'kind' => $transaction->kind, 'amount' => (string) $transaction->amount,
            ]);
    }
}
