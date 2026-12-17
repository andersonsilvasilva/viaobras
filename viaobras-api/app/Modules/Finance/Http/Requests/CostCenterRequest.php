<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\CostCenter;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /finance/cost-centers e PUT /finance/cost-centers/{uuid}. O código é único na organização. */
class CostCenterRequest extends TenantRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $current = $creating ? null : CostCenter::query()->where('uuid', $this->route('uuid'))->firstOrFail();

        return [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'max:30', 'regex:/^[\pL\pN._-]+$/u',
                Rule::unique('cost_centers', 'code')->where('tenant_id', $this->tenantId())->ignore($current?->id)],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'código', 'name' => 'nome', 'status' => 'situação'];
    }

    public function messages(): array
    {
        return ['code.regex' => 'O código aceita letras, números, ponto, hífen e sublinhado, sem espaços.'];
    }
}
