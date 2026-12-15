<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionInvoice;
use App\Modules\Platform\Services\Billing\AccountBilling;
use App\Modules\Platform\Services\Billing\ChargeService;
use App\Modules\Platform\Services\Billing\InvoiceService;
use App\Modules\Platform\Services\Billing\SubscriptionService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Minha assinatura": o administrador da organização vê plano, cobranças e baixas e pega a segunda via (PIX e link de
 * pagamento). Só enxerga a PRÓPRIA organização; nunca vê taxas, motivos internos nem dados de outras organizações.
 * Continua funcionando com a organização somente para consulta (é por aqui que ela paga).
 */
class AccountSubscriptionController extends Controller
{
    public function __construct(private readonly ChargeService $charges) {}

    public function show(Request $request): JsonResponse
    {
        $organizationId = (int) $request->attributes->get('tenant')->getKey();
        $subscription = Subscription::query()->with(['invoices.payments', 'invoices.charges'])->where('organization_id', $organizationId)->where('status', 'active')->first();

        return response()->json(['data' => [
            'billing' => AccountBilling::state($organizationId),
            'subscription' => $subscription === null ? null : $this->subscription($subscription),
        ]]);
    }

    /** Gera (ou reaproveita) o PIX ou o link de pagamento de uma cobrança em aberto. */
    public function charge(Request $request, string $uuid): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['pix', 'link'])]])['kind'];
        $this->charges->create($request->user(), $this->invoice($request, $uuid), $kind);

        return $this->show($request)->setStatusCode(201);
    }

    /** Envia a cobrança (com PIX e link) para o e-mail de contato da organização. */
    public function send(Request $request, string $uuid): JsonResponse
    {
        $this->charges->send($request->user(), $this->invoice($request, $uuid));

        return $this->show($request);
    }

    private function invoice(Request $request, string $uuid): SubscriptionInvoice
    {
        $organizationId = (int) $request->attributes->get('tenant')->getKey();

        return SubscriptionInvoice::query()->where('uuid', $uuid)->where('organization_id', $organizationId)
            ->whereHas('subscription', fn ($q) => $q->where('status', 'active'))->first()
            ?? throw ApiException::notFound('Cobrança não encontrada.');
    }

    /** @return array<string, mixed> */
    private function subscription(Subscription $subscription): array
    {
        $today = SubscriptionService::today();

        return [
            'plan' => $subscription->plan,
            'plan_label' => config("viaobras.plans.{$subscription->plan}.label", $subscription->plan),
            'cycle' => $subscription->cycle,
            'amount' => (string) $subscription->amount,
            'due_day' => (int) $subscription->due_day,
            'since' => $subscription->created_at->toDateString(),
            'invoices' => $subscription->invoices->sortByDesc('id')->values()->map(function (SubscriptionInvoice $i) use ($today): array {
                $overdue = $i->status === 'pending' && $i->due_on->lt($today);

                return [
                    'uuid' => $i->uuid, 'description' => $i->description, 'kind' => $i->kind, 'due_on' => $i->due_on->toDateString(),
                    'amount' => (string) $i->amount, 'paid_amount' => InvoiceService::paid($i), 'status' => $i->status,
                    'situation' => $i->status === 'pending' ? ($overdue ? 'overdue' : 'pending') : $i->status,
                    'days_overdue' => $overdue ? (int) $i->due_on->diffInDays($today) : 0, 'paid_on' => $i->paid_on?->toDateString(),
                    'payments' => $i->payments->whereNull('reversed_at')->map(fn ($p) => ['amount' => (string) $p->amount, 'paid_on' => $p->paid_on->toDateString(), 'method' => $p->method])->values()->all(),
                    // só o que ainda dá para pagar: PIX/link vencido não aparece
                    'charges' => $i->status === 'pending' ? $i->charges->groupBy('kind')->map(fn ($g) => $g->last())->filter(fn (SubscriptionCharge $c) => $c->isUsable())
                        ->map(fn (SubscriptionCharge $c) => ['kind' => $c->kind, 'expires_at' => $c->expires_at?->toIso8601String(), 'qr_code' => $c->qr_code, 'qr_code_base64' => $c->qr_code_base64, 'checkout_url' => $c->checkout_url])->values()->all() : [],
                ];
            })->all(),
        ];
    }
}
