<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\Company;
use App\Models\Contract;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\FinancialCategory;
use App\Models\Project;
use App\Models\Supplier;
use App\Modules\Finance\Services\CostCenterAllocation;
use App\Modules\Finance\Services\TaxRetention;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/**
 * POST /finance/{payables|receivables} e PUT .../{uuid}. A empresa é fixada na criação; `amount` na criação é o TOTAL,
 * dividido em `installments` parcelas mensais. Coerência entre empresa, parte, obra, contrato e categoria e o que pode
 * mudar depois de movimentado são regras do TitleService.
 */
class TitleRequest extends TenantRequest
{
    protected array $uuidRefs = [
        'company_uuid' => [Company::class, 'company_id'],
        'supplier_uuid' => [Supplier::class, 'supplier_id'],
        'customer_uuid' => [Customer::class, 'customer_id'],
        'project_uuid' => [Project::class, 'project_id'],
        'contract_uuid' => [Contract::class, 'contract_id'],
        'category_uuid' => [FinancialCategory::class, 'category_id'],
    ];

    /** A linha digitável vem com pontos e espaços; guarda só os dígitos. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('boleto_line'))) {
            $this->merge(['boleto_line' => preg_replace('/\D/', '', $this->input('boleto_line')) ?: null]);
        }
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';
        $payable = $this->route('direction') === 'payables';

        return [
            'company_uuid' => [$creating ? 'required' : 'prohibited', 'uuid', $this->existsInTenant('companies')],
            'supplier_uuid' => $payable ? [$required, 'uuid', $this->existsInTenant('suppliers')] : ['prohibited'],
            'customer_uuid' => $payable ? ['prohibited'] : [$required, 'uuid', $this->existsInTenant('customers')],
            'project_uuid' => ['sometimes', 'nullable', 'uuid', $this->existsInTenant('projects')],
            'contract_uuid' => ['sometimes', 'nullable', 'uuid', $this->existsInTenant('contracts', softDeletes: false)],
            'category_uuid' => ['sometimes', 'nullable', 'uuid', $this->existsInTenant('financial_categories', softDeletes: false)],
            'stage' => ['sometimes', 'nullable', 'string', 'regex:/^(base|plan):\d+$/'],
            'description' => [$required, 'string', 'max:200'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'boleto_line' => ['sometimes', 'nullable', 'string', 'regex:/^\d{44}$|^\d{47}$|^\d{48}$/'],
            'pix_code' => ['sometimes', 'nullable', 'string', 'max:600'],
            'issue_date' => ['sometimes', 'date_format:Y-m-d'],
            'due_date' => [$required, 'date_format:Y-m-d'],
            'amount' => [$required, 'numeric', 'gt:0', 'max:9999999999999.99', 'decimal:0,2'],
            'installments' => [$creating ? 'sometimes' : 'prohibited', 'integer', 'between:1,120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'allocations' => ['sometimes', 'nullable', 'array', 'max:'.CostCenterAllocation::MAX_LINES],
            'allocations.*.cost_center_uuid' => ['required', 'uuid', 'distinct', $this->existsInTenant('cost_centers', softDeletes: false)],
            'allocations.*.percent' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'taxes' => ['sometimes', 'nullable', 'array', 'max:'.count(TaxRetention::LABELS)],
            'taxes.*.key' => ['required', Rule::in(array_keys(TaxRetention::LABELS)), 'distinct'],
            'taxes.*.percent' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'taxes.*.retain' => ['sometimes', 'boolean'],
        ];
    }

    public function payload(): array
    {
        $data = parent::payload();
        if (array_key_exists('stage', $data)) {
            [$kind, $id] = $data['stage'] === null ? [null, null] : explode(':', $data['stage']);
            $data['budget_group_id'] = $kind === 'base' ? (int) $id : null;
            $data['schedule_task_id'] = $kind === 'plan' ? (int) $id : null;
            unset($data['stage']);
        }

        if (array_key_exists('allocations', $data)) {
            $ids = CostCenter::query()->whereIn('uuid', array_column($data['allocations'] ?? [], 'cost_center_uuid'))->pluck('id', 'uuid');
            $data['allocations'] = array_map(fn (array $l) => ['cost_center_id' => (int) $ids[$l['cost_center_uuid']], 'percent' => (string) $l['percent']], $data['allocations'] ?? []);
        }

        return $data;
    }

    public function attributes(): array
    {
        return [
            'company_uuid' => 'empresa', 'supplier_uuid' => 'fornecedor', 'customer_uuid' => 'cliente', 'project_uuid' => 'obra',
            'contract_uuid' => 'contrato', 'category_uuid' => 'categoria', 'description' => 'descrição', 'document_number' => 'documento', 'boleto_line' => 'linha digitável do boleto', 'pix_code' => 'código PIX',
            'issue_date' => 'emissão', 'due_date' => 'vencimento', 'amount' => 'valor', 'installments' => 'parcelas', 'notes' => 'observações', 'stage' => 'etapa', 'taxes' => 'impostos', 'allocations' => 'rateio', 'allocations.*.percent' => 'percentual do rateio', 'allocations.*.cost_center_uuid' => 'centro de custo', 'taxes.*.percent' => 'percentual do imposto',
        ];
    }
}
