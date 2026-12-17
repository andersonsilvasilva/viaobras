<?php

namespace App\Modules\Finance\Http\Resources;

use App\Models\AccountPayable;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\CostCenterAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Título a pagar ou a receber. Valores como TEXTO exato. `abilities` = o que quem consulta pode fazer agora (a API
 * confere de novo). Movimentações só no detalhe.
 *
 * @mixin AccountTitle
 */
class TitleResource extends JsonResource
{
    /** @var array<string, bool>|null */
    public ?array $abilities = null;

    /** @param array<string, bool> $abilities */
    public function withAbilities(array $abilities): static
    {
        $this->abilities = $abilities;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $party = $this->resource->relationLoaded('party') ? $this->resource->party : null;
        $employee = $this->resource instanceof AccountPayable && $this->resource->employee_id !== null ? $this->resource->employee : null;
        $party ??= $employee;

        return [
            'uuid' => $this->uuid,
            'direction' => $this->resource instanceof AccountPayable ? 'payables' : 'receivables',
            'description' => $this->description,
            'document_number' => $this->document_number,
            'boleto_line' => $this->boleto_line,
            'pix_code' => $this->pix_code,
            'installment_number' => $this->installment_number,
            'installments_total' => $this->installments_total,
            'issue_date' => $this->issue_date->toDateString(),
            'due_date' => $this->due_date->toDateString(),
            'amount' => (string) $this->amount,
            'interest' => (string) $this->interest,
            'penalty' => (string) $this->penalty,
            'discount' => (string) $this->discount,
            'amount_paid' => (string) $this->amount_paid,
            'taxes' => $this->taxes,
            'retention_total' => (string) $this->retention_total,
            'balance' => $this->resource->balance(),
            'status' => $this->status,
            'overdue' => $this->resource->isOverdue(),
            'notes' => $this->notes,
            'stage' => $this->resource->stage(),
            'cancel_reason' => $this->cancel_reason,
            'party' => $party === null ? null : ['uuid' => $party->uuid, 'name' => $party->name ?? $party->trade_name ?? $party->legal_name, 'bank_accounts' => $party->bank_accounts ?? []],
            'from_hr' => $this->resource->getAttribute('hr_payment_id') !== null,
            'hr_payment_uuid' => $this->resource->getAttribute('hr_payment_id') === null ? null : $this->resource->hrPayment?->uuid,
            'company' => $this->whenLoaded('company', fn () => ['uuid' => $this->company->uuid, 'name' => $this->company->trade_name ?: $this->company->legal_name]),
            'project' => $this->whenLoaded('project', fn () => $this->project?->only(['uuid', 'code', 'name'])),
            'contract' => $this->whenLoaded('contract', fn () => $this->contract?->only(['uuid', 'code'])),
            'category' => $this->whenLoaded('category', fn () => $this->category?->only(['uuid', 'name'])),
            'allocations' => $this->whenLoaded('allocations', function () {
                $split = app(CostCenterAllocation::class)->split($this->resource, (string) $this->amount);

                return $this->resource->allocations->map(fn ($l) => [
                    'cost_center' => $l->costCenter?->only(['uuid', 'code', 'name']), 'percent' => (string) $l->percent, 'amount' => $split[$l->cost_center_id] ?? '0.00',
                ])->values()->all();
            }),
            'transactions' => $this->whenLoaded('transactions', fn () => TransactionResource::collection($this->resource->transactions)->resolve($request)),
            'abilities' => $this->when($this->abilities !== null, fn () => $this->abilities),
        ];
    }
}
