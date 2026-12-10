<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\BankBranch;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** POST /finance/accounts e PUT /finance/accounts/{uuid}. Empresa, saldo inicial e data são fixados na criação. */
class AccountRequest extends TenantRequest
{
    protected array $uuidRefs = ['company_uuid' => [Company::class, 'company_id']];

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $current = $creating ? null : FinancialAccount::query()->where('uuid', $this->route('uuid'))->firstOrFail();
        $companyId = $current?->company_id ?? Company::query()->where('uuid', $this->input('company_uuid'))->value('id') ?? 0;
        $once = $creating ? 'required' : 'prohibited';

        return [
            'company_uuid' => [$once, 'uuid', $this->existsInTenant('companies')],
            'kind' => [$once, Rule::in(FinancialAccount::KINDS)],
            'opening_balance' => [$creating ? 'sometimes' : 'prohibited', 'numeric', 'between:-9999999999999.99,9999999999999.99', 'decimal:0,2'],
            'opening_date' => [$once, 'date_format:Y-m-d'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('financial_accounts', 'name')->where('tenant_id', $this->tenantId())->where('company_id', $companyId)->ignore($current?->id)],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'bank_branch_cnpj' => ['sometimes', 'nullable', 'string', Rule::exists('bank_branches', 'cnpj')],
            'account_number' => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
    }

    public function payload(): array
    {
        $data = parent::payload();
        if (array_key_exists('bank_branch_cnpj', $data)) {
            $data['bank_branch_id'] = $data['bank_branch_cnpj'] === null ? null : BankBranch::query()->where('cnpj', $data['bank_branch_cnpj'])->value('id');
            unset($data['bank_branch_cnpj']);
        }

        return $data;
    }

    public function attributes(): array
    {
        return ['company_uuid' => 'empresa', 'kind' => 'tipo', 'opening_balance' => 'saldo inicial', 'opening_date' => 'data do saldo inicial', 'name' => 'nome', 'bank_branch_cnpj' => 'agência', 'account_number' => 'número da conta'];
    }
}
