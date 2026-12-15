<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Modules\Budgets\Support\Dec;

/** Como assinaturas, cobranças e baixas saem na API da plataforma. Nunca inclui dados de negócio da organização. */
final class BillingPresenter
{
    /** @return array<string, mixed> */
    public static function subscription(Subscription $subscription, bool $withInvoices = false): array
    {
        $today = SubscriptionService::today();
        $invoices = $subscription->invoices;
        $open = $invoices->where('status', 'pending');
        $overdue = $open->filter(fn (SubscriptionInvoice $i) => $i->due_on->lt($today));

        return [
            'uuid' => $subscription->uuid,
            'organization' => ['uuid' => $subscription->organization->uuid, 'name' => $subscription->organization->name],
            'plan' => $subscription->plan,
            'plan_label' => config("viaobras.plans.{$subscription->plan}.label", $subscription->plan),
            'cycle' => $subscription->cycle,
            'amount' => (string) $subscription->amount,
            'setup_fee' => (string) $subscription->setup_fee,
            'first_due_on' => $subscription->first_due_on->toDateString(),
            'due_day' => (int) $subscription->due_day,
            'status' => $subscription->status,
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'cancel_reason' => $subscription->cancel_reason,
            'open_amount' => Dec::round(Dec::add('0', ...$open->map(fn (SubscriptionInvoice $i) => Dec::sub((string) $i->amount, InvoiceService::paid($i)))->all())),
            'open_count' => $open->count(),
            'overdue_count' => $overdue->count(),
            'oldest_overdue_days' => $overdue->isEmpty() ? 0 : (int) $overdue->min('due_on')->diffInDays($today),
            'next_due_on' => $open->min('due_on')?->toDateString(),
            'created_at' => $subscription->created_at->toIso8601String(),
            ...($withInvoices ? ['invoices' => $invoices->map(fn (SubscriptionInvoice $i) => self::invoice($i))->values()->all()] : []),
        ];
    }

    /** @return array<string, mixed> */
    public static function invoice(SubscriptionInvoice $invoice): array
    {
        $today = SubscriptionService::today();
        $paid = InvoiceService::paid($invoice);
        $overdue = $invoice->status === 'pending' && $invoice->due_on->lt($today);

        return [
            'uuid' => $invoice->uuid,
            'sequence' => (int) $invoice->sequence,
            'kind' => $invoice->kind,
            'description' => $invoice->description,
            'period_start' => $invoice->period_start?->toDateString(),
            'period_end' => $invoice->period_end?->toDateString(),
            'due_on' => $invoice->due_on->toDateString(),
            'amount' => (string) $invoice->amount,
            'paid_amount' => $paid,
            'open_amount' => $invoice->status === 'pending' ? Dec::round(Dec::sub((string) $invoice->amount, $paid)) : '0.00',
            'status' => $invoice->status,
            'situation' => $invoice->status === 'pending' ? ($overdue ? 'overdue' : 'pending') : $invoice->status,
            'days_overdue' => $overdue ? (int) $invoice->due_on->diffInDays($today) : 0,
            'paid_on' => $invoice->paid_on?->toDateString(),
            'cancelled_at' => $invoice->cancelled_at?->toIso8601String(),
            'cancel_reason' => $invoice->cancel_reason,
            'automatic' => $invoice->issued_by === null,
            'payments' => $invoice->payments->map(fn (SubscriptionPayment $p) => self::payment($p))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function payment(SubscriptionPayment $payment): array
    {
        return [
            'uuid' => $payment->uuid, 'amount' => (string) $payment->amount, 'paid_on' => $payment->paid_on->toDateString(),
            'method' => $payment->method, 'source' => $payment->source, 'note' => $payment->note,
            'reversed' => $payment->isReversed(), 'reversed_at' => $payment->reversed_at?->toIso8601String(), 'reversal_reason' => $payment->reversal_reason,
        ];
    }
}
