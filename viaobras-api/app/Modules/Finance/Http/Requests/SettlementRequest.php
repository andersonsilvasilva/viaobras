<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Models\PaymentMethod;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /finance/{payables|receivables}/{uuid}/settlements. */
class SettlementRequest extends TenantRequest
{
    protected array $uuidRefs = [
        'account_uuid' => [FinancialAccount::class, 'account_id'],
        'payment_method_uuid' => [PaymentMethod::class, 'payment_method_id'],
    ];

    public function rules(): array
    {
        $extra = ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'];

        return [
            'account_uuid' => ['required', 'uuid', $this->existsInTenant('financial_accounts', softDeletes: false)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99', 'decimal:0,2'],
            'interest' => $extra,
            'penalty' => $extra,
            'discount' => $extra,
            'occurred_on' => ['sometimes', 'date_format:Y-m-d'],
            'method' => ['sometimes', 'nullable', Rule::in(FinancialTransaction::METHODS)],
            'payment_method_uuid' => ['sometimes', 'nullable', 'uuid', $this->existsInTenant('payment_methods', softDeletes: false)],
            'destination' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    public function attributes(): array
    {
        return ['account_uuid' => 'conta', 'amount' => 'valor', 'interest' => 'juros', 'penalty' => 'multa', 'discount' => 'desconto',
            'occurred_on' => 'data', 'method' => 'tipo de pagamento', 'payment_method_uuid' => 'forma de pagamento', 'destination' => 'destino'];
    }
}
