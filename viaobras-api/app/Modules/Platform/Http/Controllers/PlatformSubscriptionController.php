<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Modules\Platform\Services\Billing\BillingPresenter;
use App\Modules\Platform\Services\Billing\ChargeService;
use App\Modules\Platform\Services\Billing\InvoiceService;
use App\Modules\Platform\Services\Billing\PaymentProviderSettings;
use App\Modules\Platform\Services\Billing\SubscriptionService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Plataforma → Assinaturas (só o administrador da plataforma): contratação, cobranças, baixa manual e estorno. */
class PlatformSubscriptionController extends Controller
{
    private const MONEY = '/^\d{1,7}(\.\d{1,2})?$/';

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceService $invoices,
        private readonly ChargeService $charges,
        private readonly PaymentProviderSettings $provider,
    ) {}

    public function index(): JsonResponse
    {
        $rows = Subscription::query()->with(['organization', 'invoices.payments', 'invoices.charges'])->orderByRaw("status = 'active' DESC")->orderByDesc('id')->get();
        $taken = $rows->where('status', 'active')->pluck('organization_id')->all();

        $available = Tenant::query()->whereNotNull('plan')->whereNotIn('id', $taken)->orderBy('name')->get()
            ->map(fn (Tenant $t) => ['uuid' => $t->uuid, 'name' => $t->name, 'plan' => $t->plan, 'plan_label' => config("viaobras.plans.{$t->plan}.label", $t->plan)])->values();

        return response()->json([
            'data' => $rows->map(fn (Subscription $s) => BillingPresenter::subscription($s))->values(),
            'available_organizations' => $available,
            'plans' => collect(config('viaobras.plans'))->map(fn (array $plan, string $key) => ['key' => $key, 'label' => $plan['label'], 'price' => $plan['price'] ?? null])->values(),
            'setup_fee' => (string) config('viaobras.billing.setup_fee'),
        ]);
    }

    public function show(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->present($this->subscription($uuid))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_uuid' => ['required', 'uuid'],
            'cycle' => ['required', Rule::in(['monthly', 'annual'])],
            'amount' => ['nullable', 'regex:'.self::MONEY],
            'setup_fee' => ['nullable', 'regex:'.self::MONEY],
            'first_due_on' => ['required', 'date_format:Y-m-d'],
        ]);
        if (isset($data['amount']) && bccomp($data['amount'], '0', 2) <= 0) {
            throw ApiException::unprocessable('amount_invalid', 'O valor da assinatura deve ser maior que zero.');
        }

        $tenant = Tenant::query()->where('uuid', $data['organization_uuid'])->firstOrFail();
        $subscription = $this->subscriptions->create($request->user(), $tenant, [
            'cycle' => $data['cycle'], 'amount' => $data['amount'] ?? null, 'setup_fee' => $data['setup_fee'] ?? null, 'first_due_on' => $data['first_due_on'],
        ]);

        return response()->json(['data' => $this->present($subscription)], 201);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        $subscription = $this->subscription($uuid);
        $this->subscriptions->cancel($request->user(), $subscription, trim($reason));

        return response()->json(['data' => $this->present($subscription)]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        $this->subscriptions->delete($request->user(), $this->subscription($uuid), trim($reason));

        return response()->json(['message' => 'Assinatura excluída.']);
    }

    /** Emite agora a próxima cobrança (a automática só emite perto do vencimento). */
    public function issue(Request $request, string $uuid): JsonResponse
    {
        $subscription = $this->subscription($uuid);
        $this->subscriptions->issueNext($subscription, $request->user(), force: true);

        return response()->json(['data' => $this->present($subscription)], 201);
    }

    public function cancelInvoice(Request $request, string $uuid): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        $invoice = SubscriptionInvoice::query()->whereHas('subscription')->where('uuid', $uuid)->firstOrFail();
        $this->invoices->cancel($request->user(), $invoice, trim($reason));

        return response()->json(['data' => $this->present($this->subscription($invoice->subscription->uuid))]);
    }

    public function pay(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'regex:'.self::MONEY],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.SubscriptionService::today()->toDateString()],
            'method' => ['required', Rule::in(['pix', 'card', 'boleto', 'transfer', 'cash', 'other'])],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        if (bccomp($data['amount'], '0', 2) <= 0) {
            throw ApiException::unprocessable('amount_invalid', 'O valor da baixa deve ser maior que zero.');
        }

        $invoice = SubscriptionInvoice::query()->whereHas('subscription')->where('uuid', $uuid)->firstOrFail();
        $this->invoices->registerPayment($request->user(), $invoice, $data);

        return response()->json(['data' => $this->present($this->subscription($invoice->subscription->uuid))], 201);
    }

    /** Mercado Pago: situação das credenciais (sem token nem segredo). */
    public function provider(): JsonResponse
    {
        return response()->json(['data' => $this->provider->status()]);
    }

    public function saveProvider(Request $request): JsonResponse
    {
        $data = $request->validate(['access_token' => ['nullable', 'string', 'min:20', 'max:300'], 'webhook_secret' => ['nullable', 'string', 'min:8', 'max:200']]);
        $this->provider->save($request->user(), $data['access_token'] ?? null, $data['webhook_secret'] ?? null);

        return response()->json(['data' => $this->provider->status()]);
    }

    public function removeProvider(Request $request): JsonResponse
    {
        $this->provider->remove($request->user());

        return response()->json(['data' => $this->provider->status()]);
    }

    /** Gera o PIX ou o link de pagamento da cobrança. */
    public function charge(Request $request, string $uuid): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['pix', 'link'])]])['kind'];
        $invoice = SubscriptionInvoice::query()->whereHas('subscription')->where('uuid', $uuid)->firstOrFail();
        $this->charges->create($request->user(), $invoice, $kind);

        return response()->json(['data' => $this->present($this->subscription($invoice->subscription->uuid))], 201);
    }

    /** Envia a cobrança por e-mail à organização (gera o PIX e o link que faltarem). */
    public function sendInvoice(Request $request, string $uuid): JsonResponse
    {
        $invoice = SubscriptionInvoice::query()->whereHas('subscription')->where('uuid', $uuid)->firstOrFail();
        $this->charges->send($request->user(), $invoice);

        return response()->json(['data' => $this->present($this->subscription($invoice->subscription->uuid))]);
    }

    public function reversePayment(Request $request, string $uuid): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        $payment = SubscriptionPayment::query()->whereHas('invoice.subscription')->where('uuid', $uuid)->firstOrFail();
        $this->invoices->reversePayment($request->user(), $payment, trim($reason));

        return response()->json(['data' => $this->present($this->subscription($payment->invoice->subscription->uuid))]);
    }

    private function subscription(string $uuid): Subscription
    {
        return Subscription::query()->with(['organization', 'invoices.payments', 'invoices.charges'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(Subscription $subscription): array
    {
        return BillingPresenter::subscription($subscription->refresh()->load(['organization', 'invoices.payments', 'invoices.charges']), withInvoices: true);
    }
}
