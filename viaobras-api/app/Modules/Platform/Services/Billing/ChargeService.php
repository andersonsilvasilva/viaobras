<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\SubscriptionCharge;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Platform\Mail\PlainTextMail;
use App\Modules\Platform\Services\MailTemplates;
use App\Modules\Shared\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Gera no Mercado Pago o PIX ou o link de pagamento de uma cobrança e envia a cobrança por e-mail à organização.
 * Uma cobrança em aberto reaproveita o PIX/link ainda válido (nunca gera em dobro); depois de vencido, gera de novo.
 */
final class ChargeService
{
    public function __construct(
        private readonly MercadoPagoClient $client,
        private readonly PaymentProviderSettings $provider,
        private readonly MailTemplates $templates,
        private readonly AuditLogger $audit,
    ) {}

    /** O PIX vale até o fim da tolerância depois do vencimento, no mínimo 1 dia e no máximo 29 dias a partir de agora. */
    public static function expiryFor(SubscriptionInvoice $invoice): CarbonImmutable
    {
        $wanted = CarbonImmutable::parse($invoice->due_on->toDateString(), 'America/Sao_Paulo')->endOfDay()->addDays((int) config('viaobras.billing.grace_days'));
        $now = CarbonImmutable::now('America/Sao_Paulo');

        return $wanted->lt($now->addDay()) ? $now->addDay() : ($wanted->gt($now->addDays(29)) ? $now->addDays(29) : $wanted);
    }

    public function create(?User $actor, SubscriptionInvoice $invoice, string $kind): SubscriptionCharge
    {
        $token = $this->provider->token();
        if ($token === null || ! $this->provider->ready()) {
            throw ApiException::unprocessable('provider_not_ready', 'Configure o Mercado Pago (token e segredo do aviso) antes de gerar cobranças.');
        }

        $lock = Cache::lock('charge-invoice-'.$invoice->getKey(), 30);
        if (! $lock->get()) {
            throw ApiException::conflict('charge_in_progress', 'Já existe uma geração em andamento para esta cobrança. Tente de novo em instantes.');
        }

        try {
            $invoice = SubscriptionInvoice::query()->with(['subscription.organization', 'payments'])->whereKey($invoice->getKey())->firstOrFail();
            if ($invoice->status !== 'pending' || ! $invoice->subscription->isActive()) {
                throw ApiException::conflict('invoice_not_pending', 'Só uma cobrança em aberto, de assinatura ativa, pode ser cobrada.');
            }

            $organization = $invoice->subscription->organization;
            $email = trim((string) $organization->email);
            if ($email === '') {
                throw ApiException::unprocessable('organization_email_missing', 'A organização não tem e-mail de contato. Cadastre em Organizações → Editar.');
            }

            $open = Dec::round(Dec::sub((string) $invoice->amount, InvoiceService::paid($invoice)));
            $existing = $invoice->charges()->where('kind', $kind)->get();
            $usable = $existing->first(fn (SubscriptionCharge $c) => $c->isUsable() && Dec::cmp((string) $c->amount, $open) === 0);
            if ($usable !== null) {
                return $usable;
            }

            $attempt = (int) $existing->max('attempt') + 1;
            $reference = $invoice->uuid;
            $key = "viaobras-{$reference}-{$kind}-{$attempt}";
            $expires = self::expiryFor($invoice);
            $title = 'ViaObras — '.$invoice->description;

            if ($kind === 'pix') {
                $made = $this->client->createPix($token, $open, $title, $reference, $email, $expires, PaymentProviderSettings::webhookUrl(), $key);
                $fields = ['provider_id' => $made['id'], 'qr_code' => $made['qr_code'], 'qr_code_base64' => $made['qr_code_base64']];
            } else {
                $made = $this->client->createPreference($token, $title, $open, $reference, $email, $expires, PaymentProviderSettings::webhookUrl(),
                    rtrim((string) config('viaobras.frontend_url'), '/'), $key);
                $fields = ['provider_id' => $made['id'], 'checkout_url' => $made['checkout_url']];
            }

            return DB::transaction(function () use ($invoice, $kind, $attempt, $open, $expires, $actor, $existing, $fields): SubscriptionCharge {
                // o que sobrou de antes deixa de valer (valor mudou ou venceu)
                foreach ($existing->where('status', 'pending') as $old) {
                    $old->forceFill(['status' => $old->expires_at !== null && $old->expires_at->isPast() ? 'expired' : 'cancelled'])->save();
                }

                $charge = SubscriptionCharge::query()->create([
                    'invoice_id' => $invoice->getKey(), 'organization_id' => $invoice->organization_id, 'kind' => $kind, 'attempt' => $attempt,
                    'amount' => $open, 'status' => 'pending', 'expires_at' => $expires, 'created_by' => $actor?->getKey(),
                ] + $fields);

                $this->audit->record(AuditEvent::BILLING_CHARGE_CREATED, tenantId: $invoice->organization_id, userId: $actor?->getKey(),
                    entityType: 'subscription_charge', entityId: $charge->getKey(),
                    new: ['invoice_id' => $invoice->getKey(), 'kind' => $kind, 'attempt' => $attempt, 'amount' => $open, 'expires_at' => $expires->toIso8601String()],
                    metadata: ['source' => $actor === null ? 'scheduler' : 'platform']);

                return $charge;
            });
        } finally {
            $lock->release();
        }
    }

    /** Envia a cobrança por e-mail à organização, com o PIX e o link de pagamento (gera os que faltarem). */
    public function send(?User $actor, SubscriptionInvoice $invoice): void
    {
        $pix = $this->create($actor, $invoice, 'pix');
        $link = $this->create($actor, $invoice, 'link');
        $invoice->loadMissing('subscription.organization');
        $organization = $invoice->subscription->organization;

        $payment = "Pagar com PIX (copia e cola):\n{$pix->qr_code}\n\nPagar com cartão ou outros meios:\n{$link->checkout_url}";
        $message = $this->templates->render('invoice', [
            'organizacao' => $organization->name,
            'descricao' => (string) $invoice->description,
            'valor' => 'R$ '.number_format((float) $pix->amount, 2, ',', '.'),
            'vencimento' => $invoice->due_on->format('d/m/Y'),
            'pagamento' => $payment,
            'validade' => $pix->expires_at?->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i') ?? '',
        ]);

        try {
            Mail::to(trim((string) $organization->email))->send(new PlainTextMail($message['subject'], $message['body']));
        } catch (Throwable $e) {
            Log::warning('Cobrança não enviada por e-mail', ['invoice' => $invoice->getKey(), 'error' => $e::class]);
            throw ApiException::unprocessable('email_not_sent', 'Não foi possível enviar o e-mail agora. Confira a caixa postal da plataforma em E-mail.');
        }

        $now = now();
        SubscriptionCharge::query()->whereKey([$pix->getKey(), $link->getKey()])->update(['sent_at' => $now]);
        $this->audit->record(AuditEvent::BILLING_CHARGE_SENT, tenantId: $invoice->organization_id, userId: $actor?->getKey(),
            entityType: 'subscription_invoice', entityId: $invoice->getKey(), new: ['sent' => true], metadata: ['source' => $actor === null ? 'scheduler' : 'platform']);
    }

    /**
     * Rotina diária: envia, uma única vez, a cobrança que já entrou na janela de emissão (ou venceu) e ainda não foi
     * enviada. Sem Mercado Pago configurado ou sem e-mail da organização, não faz nada. Devolve quantas enviou.
     */
    public function sendPending(): int
    {
        if (! $this->provider->ready()) {
            return 0;
        }

        $limit = SubscriptionService::today()->addDays((int) config('viaobras.billing.issue_lead_days'))->toDateString();
        $sent = 0;
        SubscriptionInvoice::query()->with('subscription.organization')->where('status', 'pending')->where('due_on', '<=', $limit)
            ->whereDoesntHave('charges', fn ($q) => $q->whereNotNull('sent_at'))
            ->whereHas('subscription', fn ($q) => $q->where('status', 'active'))->orderBy('id')->each(function (SubscriptionInvoice $invoice) use (&$sent): void {
                if (trim((string) $invoice->subscription->organization->email) === '') {
                    return;
                }
                try {
                    $this->send(null, $invoice);
                    $sent++;
                } catch (Throwable $e) {
                    Log::warning('Envio automático da cobrança falhou', ['invoice' => $invoice->getKey(), 'error' => $e::class]);
                }
            });

        return $sent;
    }
}
