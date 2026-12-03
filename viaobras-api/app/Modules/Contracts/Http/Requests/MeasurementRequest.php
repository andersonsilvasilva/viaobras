<?php

namespace App\Modules\Contracts\Http\Requests;

use App\Models\FinancialCategory;
use App\Modules\Teams\Http\Requests\TenantRequest;

/** Cabeçalho, quantidades, fluxo e envio ao Financeiro das medições — regras pela rota (nome sem o prefixo v1.). */
class MeasurementRequest extends TenantRequest
{
    protected array $uuidRefs = ['category_uuid' => [FinancialCategory::class, 'category_id']];

    public function rules(): array
    {
        $name = preg_replace('/^v1\./', '', (string) $this->route()?->getName());
        $required = $name === 'measurements.store' ? 'required' : 'sometimes';

        return match ($name) {
            'measurements.store', 'measurements.update' => [
                'period_start' => [$required, 'date_format:Y-m-d'],
                'period_end' => [$required, 'date_format:Y-m-d'],
                'notes' => ['nullable', 'string', 'max:5000'],
            ],
            'measurements.items' => [
                'items' => ['present', 'array', 'max:2000'],
                'items.*.contract_item_id' => ['required', 'integer', 'distinct'],
                'items.*.quantity' => ['required', 'numeric', 'between:-99999999999.9999,99999999999.9999', 'decimal:0,4'],
            ],
            'measurements.workflow' => ['reason' => ['nullable', 'string', 'max:1000']],
            'measurements.title' => [
                'due_date' => ['required', 'date_format:Y-m-d'],
                'category_uuid' => ['nullable', 'uuid', $this->existsInTenant((new FinancialCategory)->getTable(), softDeletes: false)],
            ],
            default => [],
        };
    }

    public function attributes(): array
    {
        return [
            'period_start' => 'início do período', 'period_end' => 'fim do período', 'items.*.quantity' => 'quantidade',
            'due_date' => 'vencimento', 'category_uuid' => 'categoria',
        ];
    }
}
