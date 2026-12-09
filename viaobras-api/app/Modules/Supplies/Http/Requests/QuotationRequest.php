<?php

namespace App\Modules\Supplies\Http\Requests;

use App\Modules\Teams\Http\Requests\TenantRequest;

/**
 * Cotações (7B): abrir, propor por fornecedor (preços por item), gerar pedidos e cancelar. As regras de negócio
 * (situação da solicitação, fornecedor da empresa da obra, itens aprovados) são do QuotationService e do
 * PurchaseOrderService; aqui só o formato.
 */
class QuotationRequest extends TenantRequest
{
    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'store' => [
                'request_uuid' => ['required', 'uuid', $this->existsInTenant('purchase_requests')],
                'notes' => ['nullable', 'string', 'max:5000'],
            ],
            'saveSupplier' => [
                'supplier_uuid' => ['required', 'uuid', $this->existsInTenant('suppliers')],
                'delivery_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
                'payment_terms' => ['nullable', 'string', 'max:200'],
                'notes' => ['nullable', 'string', 'max:500'],
                'prices' => ['present', 'array', 'max:200'],
                'prices.*.item_id' => ['required', 'integer', 'distinct'],
                'prices.*.unit_price' => ['nullable', 'string', 'max:20'],
            ],
            'order' => [
                'choices' => ['required', 'array', 'min:1', 'max:200'],
                'choices.*.item_id' => ['required', 'integer', 'distinct'],
                'choices.*.supplier_uuid' => ['required', 'uuid', $this->existsInTenant('suppliers')],
            ],
            'cancel' => ['reason' => ['required', 'string', 'max:1000']],
            default => [],
        };
    }

    /** @return array<int, string> id do item => preço unitário (texto exato) */
    public function prices(): array
    {
        return collect($this->validated('prices', []))->mapWithKeys(fn (array $p) => [(int) $p['item_id'] => (string) ($p['unit_price'] ?? '')])->all();
    }

    public function attributes(): array
    {
        return ['reason' => 'motivo', 'delivery_days' => 'prazo de entrega', 'payment_terms' => 'condição de pagamento'];
    }
}
