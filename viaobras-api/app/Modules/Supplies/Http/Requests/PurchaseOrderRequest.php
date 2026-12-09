<?php

namespace App\Modules\Supplies\Http\Requests;

use App\Modules\Teams\Http\Requests\TenantRequest;

/**
 * POST /purchase-orders (pedido direto, sem cotação) e PUT /purchase-orders/{uuid} (rascunho: cabeçalho e preços).
 * Preços chegam como texto exato; as regras de valor são do PurchaseOrderService.
 */
class PurchaseOrderRequest extends TenantRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'request_uuid' => [$creating ? 'required' : 'prohibited', 'uuid', $this->existsInTenant('purchase_requests')],
            'supplier_uuid' => [$creating ? 'required' : 'prohibited', 'uuid', $this->existsInTenant('suppliers')],
            'delivery_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'prices' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'prices.*.item_id' => ['required', 'integer', 'distinct'],
            'prices.*.unit_price' => ['required', 'string', 'max:20'],
        ];
    }

    /** @return array{delivery_days?: ?int, payment_terms?: ?string, notes?: ?string} */
    public function headerData(): array
    {
        return array_intersect_key($this->validated(), array_flip(['delivery_days', 'payment_terms', 'notes']));
    }

    /** @return array<int, string>|null id do item => preço unitário */
    public function prices(): ?array
    {
        if (! $this->has('prices')) {
            return null;
        }

        return collect($this->validated('prices'))->mapWithKeys(fn (array $p) => [(int) $p['item_id'] => (string) $p['unit_price']])->all();
    }

    public function attributes(): array
    {
        return ['delivery_days' => 'prazo de entrega', 'payment_terms' => 'condição de pagamento'];
    }
}
