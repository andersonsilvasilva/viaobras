<?php

namespace App\Modules\Stock\Http\Requests;

use App\Models\StockAdjustment;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** Entradas do estoque (Fase 7C): uma classe, regras por ação do controlador. As regras de negócio ficam nos serviços. */
class StockRequest extends TenantRequest
{
    public function rules(): array
    {
        $item = ['required', 'uuid', $this->existsInTenant('inventory_items', softDeletes: false)];
        $warehouse = ['required', 'uuid', $this->existsInTenant('warehouses', softDeletes: false)];
        $lines = [
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_uuid' => $item,
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ];

        return match ($this->route()->getActionMethod()) {
            'storeWarehouse' => [
                'name' => ['required', 'string', 'max:150'],
                'project_uuid' => ['nullable', 'uuid', $this->existsInTenant('projects')],
                'company_uuid' => ['required_without:project_uuid', 'nullable', 'uuid', $this->existsInTenant('companies')],
            ],
            'updateWarehouse' => [
                'name' => ['sometimes', 'string', 'max:150'],
                'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            ],
            'setMinimum' => ['min_stock' => ['present', 'nullable', 'numeric', 'gte:0', 'max:999999999']],
            'issue' => $lines + [
                'warehouse_uuid' => $warehouse,
                'project_uuid' => ['nullable', 'uuid', $this->existsInTenant('projects')],
                'withdrawn_by' => ['required', 'string', 'max:150'],
                'occurred_on' => ['nullable', 'date_format:Y-m-d'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ],
            'transfer' => $lines + [
                'from_uuid' => $warehouse,
                'to_uuid' => ['required', 'uuid', 'different:from_uuid', $this->existsInTenant('warehouses', softDeletes: false)],
                'occurred_on' => ['nullable', 'date_format:Y-m-d'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ],
            'storeAdjustment' => [
                'warehouse_uuid' => $warehouse,
                'item_uuid' => $item,
                'reason' => ['required', Rule::in(StockAdjustment::REASONS)],
                'delta' => ['nullable', 'numeric', 'max:999999999', 'min:-999999999', 'required_without:counted_quantity'],
                'counted_quantity' => ['nullable', 'numeric', 'gte:0', 'max:999999999', 'prohibits:delta'],
                'notes' => ['required', 'string', 'max:1000'],
            ],
            'decideAdjustment' => [
                'approve' => ['required', 'boolean'],
                'note' => ['nullable', 'string', 'max:1000'],
            ],
            default => [],
        };
    }

    public function attributes(): array
    {
        return ['name' => 'nome', 'withdrawn_by' => 'quem retirou', 'lines' => 'itens', 'lines.*.quantity' => 'quantidade', 'notes' => 'observação',
            'delta' => 'diferença', 'counted_quantity' => 'quantidade contada', 'min_stock' => 'estoque mínimo', 'occurred_on' => 'data'];
    }
}
