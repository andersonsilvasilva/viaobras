<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/** Cobranças: cancelamento, baixa manual e estorno da baixa. Tudo auditado; nada é apagado. */
final class InvoiceService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Soma das baixas que valem (as estornadas não contam). */
    public static function paid(SubscriptionInvoice $invoice): string
    {
        return Dec::round(Dec::add('0', ...$invoice->payments->whereNull('reversed_at')->pluck('amount')->map(fn ($a) => (string) $a)->all()));
    }

    public function cancel(User $actor, SubscriptionInvoice $invoice, string $reason): void
    {
        DB::transaction(function () use ($actor, $invoice, $reason): void {
            $current = SubscriptionInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status !== 'pending') {
                throw ApiException::conflict('invoice_not_pending', 'Só uma cobrança em aberto pode ser cancelada.');
            }
            if ($current->payments()->whereNull('reversed_at')->exists()) {
                throw ApiException::conflict('invoice_has_payments', 'Esta cobrança já tem baixa: estorne a baixa antes de cancelar.');
            }

            $current->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'cancelled_by' => $actor->getKey()])->save();
            $this->audit->record(AuditEvent::BILLING_INVOICE_CANCELLED, tenantId: $current->organization_id, userId: $actor->getKey(),
                entityType: 'subscription_invoice', entityId: $current->getKey(), old: ['status' => 'pending'], new: ['status' => 'cancelled'],
                metadata: ['reason' => $reason, 'source' => 'platform']);
        });
    }

    /** @param  array{amount: string, paid_on: string, method: string, note: ?string}  $data */
    public function registerPayment(User $actor, SubscriptionInvoice $invoice, array $data): SubscriptionPayment
    {
        return DB::transaction(function () use ($actor, $invoice, $data): SubscriptionPayment {
            $current = SubscriptionInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status !== 'pending') {
                throw ApiException::conflict('invoice_not_pending', $current->status === 'paid' ? 'Esta cobrança já está paga.' : 'Esta cobrança foi cancelada.');
            }

            $amount = Dec::round($data['amount']);
            $remaining = Dec::sub((string) $current->amount, self::paid($current->load('payments')));
            if (Dec::cmp($amount, $remaining) > 0) {
                throw ApiException::unprocessable('payment_exceeds_balance', 'O valor é maior do que falta pagar ('.number_format((float) $remaining, 2, ',', '.').').');
            }

            $payment = SubscriptionPayment::query()->create([
                'invoice_id' => $current->getKey(), 'organization_id' => $current->organization_id, 'amount' => $amount,
                'paid_on' => $data['paid_on'], 'method' => $data['method'], 'source' => 'manual', 'note' => $data['note'] ?? null,
                'registered_by' => $actor->getKey(),
            ]);

            $settled = Dec::cmp($amount, $remaining) === 0;
            if ($settled) {
                $current->forceFill(['status' => 'paid', 'paid_on' => $data['paid_on']])->save();
            }

            $this->audit->record(AuditEvent::BILLING_PAYMENT_REGISTERED, tenantId: $current->organization_id, userId: $actor->getKey(),
                entityType: 'subscription_payment', entityId: $payment->getKey(),
                new: ['invoice_id' => $current->getKey(), 'amount' => $amount, 'paid_on' => $data['paid_on'], 'method' => $data['method'], 'invoice_settled' => $settled],
                metadata: ['source' => 'platform']);

            return $payment;
        });
    }

    public function reversePayment(User $actor, SubscriptionPayment $payment, string $reason): void
    {
        DB::transaction(function () use ($actor, $payment, $reason): void {
            $invoice = SubscriptionInvoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $current = SubscriptionPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($current->isReversed()) {
                throw ApiException::conflict('payment_already_reversed', 'Esta baixa já foi estornada.');
            }

            $current->forceFill(['reversed_at' => now(), 'reversal_reason' => $reason, 'reversed_by' => $actor->getKey()])->save();
            if ($invoice->status === 'paid') {
                $invoice->forceFill(['status' => 'pending', 'paid_on' => null])->save();
            }

            $this->audit->record(AuditEvent::BILLING_PAYMENT_REVERSED, tenantId: $current->organization_id, userId: $actor->getKey(),
                entityType: 'subscription_payment', entityId: $current->getKey(), old: ['amount' => (string) $current->amount],
                new: ['invoice_id' => $invoice->getKey(), 'invoice_status' => 'pending'], metadata: ['reason' => $reason, 'source' => 'platform']);
        });
    }
}
