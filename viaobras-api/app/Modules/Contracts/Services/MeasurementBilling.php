<?php

namespace App\Modules\Contracts\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Contract;
use App\Models\Measurement;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Leva a medição aprovada ao Financeiro, por ação explícita (D-F11): um título pelo valor LÍQUIDO — a receber no
 * contrato com cliente, a pagar no contrato com fornecedor. Só um título válido por medição; se ele for cancelado,
 * pode ser gerado outro.
 */
final class MeasurementBilling
{
    public function __construct(
        private readonly TitleService $titles,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    public function title(Measurement $measurement): ?AccountTitle
    {
        return $measurement->receivable ?? $measurement->payable;
    }

    public function bill(Measurement $measurement, string $dueDate, ?int $categoryId, User $actor): AccountTitle
    {
        return DB::transaction(function () use ($measurement, $dueDate, $categoryId, $actor) {
            $contract = Contract::query()->whereKey($measurement->contract_id)->lockForUpdate()->firstOrFail();
            $measurement = Measurement::query()->whereKey($measurement->id)->lockForUpdate()->firstOrFail();

            if ($measurement->status !== 'approved') {
                throw new DomainRuleException('Só medição aprovada vai para o Financeiro.');
            }
            if (Dec::cmp((string) $measurement->net_value, '0') <= 0) {
                throw new DomainRuleException('Medição sem valor positivo não gera título.');
            }
            $current = $this->title($measurement);
            if ($current !== null && $current->status !== 'canceled') {
                throw new DomainRuleException('Esta medição já está no Financeiro.');
            }

            $receivable = $contract->kind === 'customer';
            $party = $receivable ? 'customer_id' : 'supplier_id';
            [$title] = $this->titles->create($receivable ? AccountReceivable::class : AccountPayable::class, [
                'company_id' => $contract->company_id,
                'project_id' => $contract->project_id,
                'contract_id' => $contract->id,
                'category_id' => $categoryId,
                $party => $contract->{$party},
                'description' => "Medição {$measurement->number} do contrato {$contract->code}",
                'document_number' => "{$contract->code} M{$measurement->number}",
                'amount' => (string) $measurement->net_value,
                'due_date' => $dueDate,
            ], 1, $actor);

            $measurement->forceFill([$receivable ? 'receivable_id' : 'payable_id' => $title->getKey()])->save();
            $this->audit->record(AuditEvent::MEASUREMENT_BILLED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'measurement', entityId: $measurement->id,
                metadata: ['number' => $measurement->number, 'title' => $title->getMorphClass(), 'amount' => (string) $title->amount]);

            return $title;
        });
    }
}
