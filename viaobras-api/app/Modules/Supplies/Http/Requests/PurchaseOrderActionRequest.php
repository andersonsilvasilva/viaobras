<?php

namespace App\Modules\Supplies\Http\Requests;

use App\Models\FinancialCategory;
use App\Modules\Teams\Http\Requests\TenantRequest;

/**
 * POST /purchase-orders/{uuid}/workflow/{action} e /purchase-orders/{uuid}/title (lançar no Financeiro). Motivo
 * obrigatório e data de emissão são regras do PurchaseOrderWorkflow.
 */
class PurchaseOrderActionRequest extends TenantRequest
{
    protected array $uuidRefs = ['category_uuid' => [FinancialCategory::class, 'category_id']];

    public function rules(): array
    {
        if ($this->route()->getActionMethod() === 'bill') {
            return [
                'due_date' => ['required', 'date_format:Y-m-d'],
                'category_uuid' => ['nullable', 'uuid', $this->existsInTenant((new FinancialCategory)->getTable(), softDeletes: false)],
            ];
        }

        return [
            'reason' => ['nullable', 'string', 'max:1000'],
            'issued_on' => [$this->route('action') === 'issue' ? 'nullable' : 'prohibited', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['reason' => 'motivo', 'issued_on' => 'data de emissão', 'due_date' => 'vencimento', 'category_uuid' => 'categoria'];
    }
}
