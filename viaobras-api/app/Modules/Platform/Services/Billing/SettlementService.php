<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Baixa automática a partir de um pagamento do Mercado Pago JÁ CONSULTADO na API (nunca do corpo do aviso, que não é de
 * confiança). Só dá baixa se o pagamento está aprovado, a referência é uma cobrança nossa em aberto e o valor é
 * exatamente o que falta pagar; qualquer outra coisa fica registrada como divergência, sem baixa. O número do pagamento
 * é único: o mesmo aviso, chegando duas vezes ou ao mesmo tempo, dá uma baixa só.
 */
final class SettlementService
{
    public const REGISTERED = 'registered';

    public const REVERSED = 'reversed';

    public const DIVERGENT = 'divergent';

    public const IGNORED = 'ignored';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed> $payment resposta de GET /v1/payments/{id} */
    public function settle(array $payment): string
    {
        $reference = (string) ($payment['external_reference'] ?? '');
        $id = (string) ($payment['id'] ?? '');
        $status = (string) ($payment['status'] ?? '');
        if ($id === '' || ! Str::isUuid($reference)) {
            return self::IGNORED;
        }

        $invoice = SubscriptionInvoice::query()->where('uuid', $reference)->first();
        if ($invoice === null) {
            return self::IGNORED;
        }

        return match (true) {
            $status === 'approved' => $this->register($invoice, $payment, $id),
            in_array($status, ['refunded', 'charged_back', 'cancelled'], true) => $this->reverse($payment, $id, $status),
            default => self::IGNORED,
        };
    }

    /** @param array<string, mixed> $payment */
    private function register(SubscriptionInvoice $invoice, array $payment, string $id): string
    {
        try {
            return DB::transaction(function () use ($invoice, $payment, $id): string {
                if (SubscriptionPayment::query()->where('external_id', $id)->exists()) {
                    return self::IGNORED;
                }

                $current = SubscriptionInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
                $amount = Dec::round((string) ($payment['transaction_amount'] ?? '0'));
                $remaining = Dec::sub((string) $current->amount, InvoiceService::paid($current->load('payments')));

                if ($current->status !== 'pending' || Dec::cmp($amount, $remaining) !== 0) {
                    $this->audit->record(AuditEvent::BILLING_PAYMENT_DIVERGENT, tenantId: $current->organization_id, entityType: 'subscription_invoice', entityId: $current->getKey(),
                        new: ['provider_payment_id' => $id, 'received_amount' => $amount, 'open_amount' => $current->status === 'pending' ? $remaining : '0.00', 'invoice_status' => $current->status],
                        metadata: ['source' => 'mercadopago', 'action' => 'sem baixa: conferir e, se for o caso, devolver o valor no Mercado Pago']);

                    return self::DIVERGENT;
                }

                $paidOn = isset($payment['date_approved']) ? CarbonImmutable::parse($payment['date_approved'])->setTimezone('America/Sao_Paulo')->toDateString() : SubscriptionService::today()->toDateString();
                $fee = isset($payment['fee_details']) ? Dec::round(Dec::add('0', ...collect($payment['fee_details'])->filter(fn ($f) => ($f['fee_payer'] ?? 'collector') === 'collector')->map(fn ($f) => (string) ($f['amount'] ?? 0))->all())) : null;
                $net = isset($payment['transaction_details']['net_received_amount']) ? Dec::round((string) $payment['transaction_details']['net_received_amount']) : null;

                $row = SubscriptionPayment::query()->create([
                    'invoice_id' => $current->getKey(), 'organization_id' => $current->organization_id, 'amount' => $amount, 'paid_on' => $paidOn,
                    'method' => self::method((string) ($payment['payment_type_id'] ?? '')), 'source' => 'mercadopago', 'external_id' => $id,
                    'fee_amount' => $fee, 'net_amount' => $net, 'note' => 'Baixa automática do Mercado Pago.',
                ]);
                $current->forceFill(['status' => 'paid', 'paid_on' => $paidOn])->save();
                $current->charges()->where('status', 'pending')->update(['status' => 'cancelled']);
                $current->charges()->where('provider_id', $id)->update(['status' => 'paid']);

                $this->audit->record(AuditEvent::BILLING_PAYMENT_RECEIVED, tenantId: $current->organization_id, entityType: 'subscription_payment', entityId: $row->getKey(),
                    new: ['invoice_id' => $current->getKey(), 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $row->method, 'provider_payment_id' => $id],
                    metadata: ['source' => 'mercadopago']);

                return self::REGISTERED;
            });
        } catch (UniqueConstraintViolationException) {
            return self::IGNORED; // outro aviso do mesmo pagamento chegou junto e já deu a baixa
        }
    }

    /** @param array<string, mixed> $payment */
    private function reverse(array $payment, string $id, string $status): string
    {
        return DB::transaction(function () use ($id, $status): string {
            $row = SubscriptionPayment::query()->where('external_id', $id)->lockForUpdate()->first();
            if ($row === null || $row->isReversed()) {
                return self::IGNORED;
            }

            $invoice = SubscriptionInvoice::query()->whereKey($row->invoice_id)->lockForUpdate()->firstOrFail();
            $row->forceFill(['reversed_at' => now(), 'reversal_reason' => "Pagamento {$status} no Mercado Pago."])->save();
            if ($invoice->status === 'paid') {
                $invoice->forceFill(['status' => 'pending', 'paid_on' => null])->save();
            }
            $this->audit->record(AuditEvent::BILLING_PAYMENT_REVERSED, tenantId: $row->organization_id, entityType: 'subscription_payment', entityId: $row->getKey(),
                old: ['amount' => (string) $row->amount], new: ['invoice_id' => $invoice->getKey(), 'invoice_status' => $invoice->status], metadata: ['reason' => $status, 'source' => 'mercadopago']);

            return self::REVERSED;
        });
    }

    private static function method(string $type): string
    {
        return match ($type) {
            'bank_transfer', 'pix' => 'pix',
            'credit_card', 'debit_card', 'prepaid_card' => 'card',
            'ticket', 'bank_slip' => 'boleto',
            default => 'other',
        };
    }
}
