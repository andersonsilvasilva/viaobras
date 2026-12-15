<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Assinaturas das organizações (ASSINATURAS_DASHBOARD_MODELO.md, parte A): contratação com valor congelado (AS-03),
 * emissão das cobranças (sozinha ou à mão) e cancelamento. Só a plataforma usa; nunca lê dados de negócio da organização.
 */
final class SubscriptionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** "Hoje" da cobrança: dia civil de Brasília (a plataforma não tem organização ativa). */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('America/Sao_Paulo')->startOfDay();
    }

    /**
     * @param  array{cycle: string, amount: ?string, setup_fee: ?string, first_due_on: string}  $data
     */
    public function create(User $actor, Tenant $tenant, array $data): Subscription
    {
        if ($tenant->plan === null) {
            throw ApiException::unprocessable('subscription_requires_plan', 'Defina o plano da organização antes de criar a assinatura.');
        }

        $cycle = $data['cycle'];
        $amount = $data['amount'] ?? config("viaobras.plans.{$tenant->plan}.price.{$cycle}");
        if ($amount === null) {
            throw ApiException::unprocessable('amount_required', 'Este plano não tem preço de tabela: informe o valor.');
        }
        $setupFee = $data['setup_fee'] ?? ($cycle === 'monthly' ? (string) config('viaobras.billing.setup_fee') : '0');
        $firstDue = CarbonImmutable::createFromFormat('!Y-m-d', $data['first_due_on'], 'America/Sao_Paulo');

        if ($firstDue->lt(self::today())) {
            throw ApiException::unprocessable('first_due_in_past', 'O primeiro vencimento não pode ser no passado.');
        }
        if ($firstDue->day > 28) {
            throw ApiException::unprocessable('due_day_invalid', 'Escolha um vencimento entre os dias 1 e 28, para valer todos os meses.');
        }

        try {
            $subscription = DB::transaction(function () use ($actor, $tenant, $cycle, $amount, $setupFee, $firstDue): Subscription {
                if (Subscription::query()->where('organization_id', $tenant->getKey())->where('status', 'active')->lockForUpdate()->exists()) {
                    throw ApiException::conflict('subscription_exists', 'Esta organização já tem uma assinatura ativa.');
                }

                $subscription = Subscription::query()->create([
                    'organization_id' => $tenant->getKey(), 'plan' => $tenant->plan, 'cycle' => $cycle,
                    'amount' => $amount, 'setup_fee' => $setupFee, 'first_due_on' => $firstDue->toDateString(),
                    'due_day' => $firstDue->day, 'created_by' => $actor->getKey(),
                ]);

                $this->audit->record(AuditEvent::BILLING_SUBSCRIPTION_CREATED, tenantId: $tenant->getKey(), userId: $actor->getKey(),
                    entityType: 'subscription', entityId: $subscription->getKey(),
                    new: ['plan' => $tenant->plan, 'cycle' => $cycle, 'amount' => $amount, 'setup_fee' => $setupFee, 'first_due_on' => $firstDue->toDateString()],
                    metadata: ['source' => 'platform']);

                if (bccomp((string) $setupFee, '0', 2) > 0) {
                    $this->issue($subscription, 0, $actor);
                }

                return $subscription;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('subscription_exists', 'Esta organização já tem uma assinatura ativa.');
        }

        $this->issueDueFor($subscription->refresh(), $actor);

        return $subscription->refresh();
    }

    public function cancel(User $actor, Subscription $subscription, string $reason): void
    {
        DB::transaction(function () use ($actor, $subscription, $reason): void {
            $current = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();
            if (! $current->isActive()) {
                throw ApiException::conflict('subscription_not_active', 'Esta assinatura já está cancelada.');
            }

            $current->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'cancelled_by' => $actor->getKey()])->save();
            $this->audit->record(AuditEvent::BILLING_SUBSCRIPTION_CANCELLED, tenantId: $current->organization_id, userId: $actor->getKey(),
                entityType: 'subscription', entityId: $current->getKey(), old: ['status' => 'active'], new: ['status' => 'cancelled'],
                metadata: ['reason' => $reason, 'source' => 'platform']);

            // cobranças em aberto e sem nenhuma baixa deixam de valer; as que já têm baixa ficam para o acerto manual
            foreach ($current->invoices()->where('status', 'pending')->get() as $invoice) {
                if ($invoice->payments()->whereNull('reversed_at')->exists()) {
                    continue;
                }
                $invoice->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Assinatura cancelada.', 'cancelled_by' => $actor->getKey()])->save();
                $this->audit->record(AuditEvent::BILLING_INVOICE_CANCELLED, tenantId: $current->organization_id, userId: $actor->getKey(),
                    entityType: 'subscription_invoice', entityId: $invoice->getKey(), old: ['status' => 'pending'], new: ['status' => 'cancelled'],
                    metadata: ['reason' => 'Assinatura cancelada.', 'source' => 'platform']);
            }
        });
    }

    /** Tira da lista uma assinatura JÁ cancelada (exclusão lógica). O histórico de cobranças e baixas permanece. */
    public function delete(User $actor, Subscription $subscription, string $reason): void
    {
        DB::transaction(function () use ($actor, $subscription, $reason): void {
            $current = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();
            if ($current->isActive()) {
                throw ApiException::conflict('subscription_active', 'Cancele a assinatura antes de excluí-la.');
            }

            $current->forceFill(['deleted_by' => $actor->getKey(), 'delete_reason' => $reason])->save();
            $this->audit->record(AuditEvent::BILLING_SUBSCRIPTION_DELETED, tenantId: $current->organization_id, userId: $actor->getKey(),
                entityType: 'subscription', entityId: $current->getKey(), old: ['plan' => $current->plan, 'cycle' => $current->cycle, 'amount' => (string) $current->amount],
                metadata: ['reason' => $reason, 'source' => 'platform']);
            $current->delete();
        });
    }

    /** Emite sozinha o que já entrou na antecedência de emissão, em todas as assinaturas ativas. Devolve quantas. */
    public function issueDue(): int
    {
        $count = 0;
        Subscription::query()->where('status', 'active')->orderBy('id')->each(function (Subscription $subscription) use (&$count): void {
            $count += $this->issueDueFor($subscription, null);
        });

        return $count;
    }

    /** Emite de uma vez as cobranças cujo prazo de antecedência já chegou (mais de uma só se o agendador ficou parado). */
    public function issueDueFor(Subscription $subscription, ?User $actor): int
    {
        $count = 0;
        while ($count < 12 && $this->issueNext($subscription, $actor, force: false) !== null) {
            $count++;
        }

        return $count;
    }

    /**
     * Emite a próxima mensalidade/anuidade. Sem `force`, só quando faltam no máximo `issue_lead_days` dias; com `force`
     * (botão da plataforma), agora. Devolve null se ainda não é hora ou se já foi emitida (nunca duplica).
     */
    public function issueNext(Subscription $subscription, ?User $actor, bool $force): ?SubscriptionInvoice
    {
        if (! $subscription->isActive()) {
            throw ApiException::conflict('subscription_not_active', 'Esta assinatura está cancelada.');
        }

        $last = (int) SubscriptionInvoice::query()->where('subscription_id', $subscription->getKey())->where('kind', 'recurring')->max('sequence');
        $sequence = $last + 1;

        if (! $force && $this->periodStart($subscription, $sequence)->subDays((int) config('viaobras.billing.issue_lead_days'))->gt(self::today())) {
            return null;
        }

        return $this->issue($subscription, $sequence, $actor);
    }

    private function periodStart(Subscription $subscription, int $sequence): CarbonImmutable
    {
        $step = $subscription->cycle === 'annual' ? 12 : 1;

        return CarbonImmutable::parse($subscription->first_due_on->toDateString(), 'America/Sao_Paulo')->addMonthsNoOverflow(($sequence - 1) * $step);
    }

    /** Sequência 0 = implantação; 1, 2, 3… = períodos. A chave única do banco impede a cobrança em dobro. */
    private function issue(Subscription $subscription, int $sequence, ?User $actor): ?SubscriptionInvoice
    {
        if ($sequence === 0) {
            $data = ['kind' => 'setup', 'description' => 'Implantação', 'period_start' => null, 'period_end' => null,
                'due_on' => $subscription->first_due_on->toDateString(), 'amount' => $subscription->setup_fee];
        } else {
            $start = $this->periodStart($subscription, $sequence);
            $end = $start->addMonthsNoOverflow($subscription->cycle === 'annual' ? 12 : 1)->subDay();
            $label = config("viaobras.plans.{$subscription->plan}.label", Str::title($subscription->plan));
            $data = [
                'kind' => 'recurring',
                'description' => $subscription->cycle === 'annual'
                    ? "Anuidade ViaObras {$label}: {$start->format('d/m/Y')} a {$end->format('d/m/Y')}"
                    : "Mensalidade ViaObras {$label}: {$start->format('m/Y')}",
                'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                'due_on' => $start->toDateString(), 'amount' => $subscription->amount,
            ];
        }

        try {
            return DB::transaction(function () use ($subscription, $sequence, $actor, $data): SubscriptionInvoice {
                $invoice = SubscriptionInvoice::query()->create([
                    ...$data, 'subscription_id' => $subscription->getKey(), 'organization_id' => $subscription->organization_id,
                    'sequence' => $sequence, 'issued_by' => $actor?->getKey(),
                ]);

                $this->audit->record(AuditEvent::BILLING_INVOICE_ISSUED, tenantId: $subscription->organization_id, userId: $actor?->getKey(),
                    entityType: 'subscription_invoice', entityId: $invoice->getKey(),
                    new: ['description' => $data['description'], 'due_on' => $data['due_on'], 'amount' => $data['amount']],
                    metadata: ['source' => $actor === null ? 'scheduler' : 'platform']);

                return $invoice;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
