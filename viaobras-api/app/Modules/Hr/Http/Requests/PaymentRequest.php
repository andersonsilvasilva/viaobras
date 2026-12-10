<?php

namespace App\Modules\Hr\Http\Requests;

use App\Models\HrPayment;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

class PaymentRequest extends TenantRequest
{
    public function rules(): array
    {
        $money = ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'];

        return [
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'competence' => ['required', 'date_format:Y-m'],
            'type' => ['required', Rule::in(HrPayment::TYPES)],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.employee_uuid' => ['required', 'uuid', 'distinct', $this->existsInTenant('employees')],
            'items.*.amount' => $money,
            'items.*.allocations' => ['sometimes', 'array', 'max:50'],
            'items.*.allocations.*.project_uuid' => ['required', 'uuid', $this->existsInTenant('projects')],
            'items.*.allocations.*.amount' => $money,
        ];
    }

    public function attributes(): array
    {
        return ['paid_on' => 'data', 'competence' => 'competência', 'type' => 'tipo', 'items' => 'pessoas', 'items.*.amount' => 'valor', 'items.*.allocations.*.amount' => 'valor da obra'];
    }
}
