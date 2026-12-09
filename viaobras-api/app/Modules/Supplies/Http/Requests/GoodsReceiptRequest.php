<?php

namespace App\Modules\Supplies\Http\Requests;

use App\Modules\Supplies\Services\GoodsReceiptService;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /purchase-orders/{uuid}/receipts e POST /receipts/{uuid}/cancel (Fase 7C). */
class GoodsReceiptRequest extends TenantRequest
{
    public function rules(): array
    {
        if ($this->route()->getActionMethod() === 'cancel') {
            return ['reason' => ['required', 'string', 'max:1000']];
        }

        return [
            'warehouse_uuid' => ['nullable', 'uuid', $this->existsInTenant('warehouses', softDeletes: false)],
            'received_on' => ['required', 'date_format:Y-m-d'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.order_item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.condition' => ['nullable', Rule::in(GoodsReceiptService::CONDITIONS)],
            'lines.*.resource_uuid' => ['nullable', 'uuid', $this->existsInTenant('resources')],
        ];
    }

    public function attributes(): array
    {
        return ['received_on' => 'data do recebimento', 'invoice_number' => 'nota fiscal', 'lines' => 'itens', 'lines.*.quantity' => 'quantidade', 'reason' => 'motivo'];
    }
}
