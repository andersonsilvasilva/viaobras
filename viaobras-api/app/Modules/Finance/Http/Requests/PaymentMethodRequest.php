<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\FinancialTransaction;
use App\Models\PaymentMethod;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /finance/payment-methods e PUT /finance/payment-methods/{uuid}. O nome é único na organização. */
class PaymentMethodRequest extends TenantRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $current = $creating ? null : PaymentMethod::query()->where('uuid', $this->route('uuid'))->firstOrFail();

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:60',
                Rule::unique('payment_methods', 'name')->where('tenant_id', $this->tenantId())->ignore($current?->id)],
            'kind' => [$creating ? 'required' : 'sometimes', Rule::in(FinancialTransaction::METHODS)],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nome', 'kind' => 'tipo', 'status' => 'situação'];
    }
}
