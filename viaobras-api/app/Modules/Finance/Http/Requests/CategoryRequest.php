<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\FinancialCategory;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /finance/categories e PUT /finance/categories/{uuid}. O tipo é fixado na criação. */
class CategoryRequest extends TenantRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $current = $creating ? null : FinancialCategory::query()->where('uuid', $this->route('uuid'))->firstOrFail();
        $kind = $current?->kind ?? $this->input('kind');

        return [
            'kind' => [$creating ? 'required' : 'prohibited', Rule::in(FinancialCategory::KINDS)],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('financial_categories', 'name')->where('tenant_id', $this->tenantId())->where('kind', $kind)->ignore($current?->id)],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    public function attributes(): array
    {
        return ['kind' => 'tipo', 'name' => 'nome', 'status' => 'situação'];
    }
}
