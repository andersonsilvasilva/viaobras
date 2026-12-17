<?php

namespace App\Modules\Finance\Http\Resources;

use App\Models\FinancialTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Movimentação (somente leitura). @mixin FinancialTransaction */
class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $title = $this->resource->relationLoaded('payable') ? ($this->resource->payable ?? $this->resource->receivable) : null;

        return [
            'uuid' => $this->uuid,
            'kind' => $this->kind,
            'direction' => $this->direction,
            'method' => $this->method,
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => $this->paymentMethod?->only(['uuid', 'name'])),
            'destination' => $this->destination,
            'occurred_on' => $this->occurred_on->toDateString(),
            'amount' => (string) $this->amount,
            'interest' => (string) $this->interest,
            'penalty' => (string) $this->penalty,
            'discount' => (string) $this->discount,
            'reason' => $this->reason,
            'reversed' => $this->resource->relationLoaded('reversal') && $this->resource->reversal !== null,
            'account' => $this->whenLoaded('account', fn () => $this->account->only(['uuid', 'name'])),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->only(['uuid', 'name'])),
            'title' => $this->when($title !== null, fn () => [
                'uuid' => $title->uuid,
                'direction' => $this->payable_id !== null ? 'payables' : 'receivables',
                'description' => $title->description,
            ]),
        ];
    }
}
