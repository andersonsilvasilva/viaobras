<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Contract;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\PaymentMethod;
use App\Models\Project;
use App\Models\Supplier;
use App\Modules\Contracts\Services\ContractAccess;
use App\Modules\Finance\Http\Requests\AccountRequest;
use App\Modules\Finance\Http\Requests\CategoryRequest;
use App\Modules\Finance\Http\Requests\CostCenterRequest;
use App\Modules\Finance\Http\Requests\PaymentMethodRequest;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\FinanceSummary;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Registry\Services\RegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Contas, categorias, listas dos formulários e resumo do Financeiro (Fase 8A). */
class RegisterController extends Controller
{
    public function __construct(
        private readonly RegistryService $registry,
        private readonly FinanceAccess $access,
        private readonly FinanceSummary $summary,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->for($request->user())]);
    }

    /** Contas com o saldo atual apenas para quem vê a organização inteira (D-F03). */
    public function accounts(Request $request): JsonResponse
    {
        $balances = $this->access->seesWholeOrganization($request->user()) ? $this->summary->balances() : null;

        return response()->json(['data' => FinancialAccount::query()->with(['company', 'bankBranch.bank'])->orderBy('name')->get()
            ->map(fn (FinancialAccount $a) => $this->account($a, $balances[$a->id] ?? null))->all()]);
    }

    public function storeAccount(AccountRequest $request): JsonResponse
    {
        $account = $this->registry->create(new FinancialAccount, $request->payload(), $request->user());

        return response()->json(['data' => $this->account($account->refresh())], 201);
    }

    public function updateAccount(AccountRequest $request, string $uuid): JsonResponse
    {
        $account = FinancialAccount::query()->where('uuid', $uuid)->firstOrFail();

        return response()->json(['data' => $this->account($this->registry->update($account, $request->payload(), $request->user()))]);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => FinancialCategory::query()->with('parent')->orderBy('id')->get()
            ->map(fn (FinancialCategory $c) => $c->summary())->all()]);
    }

    public function storeCategory(CategoryRequest $request): JsonResponse
    {
        $category = $this->registry->create(new FinancialCategory, $request->payload(), $request->user());

        return response()->json(['data' => $category->refresh()->summary()], 201);
    }

    public function updateCategory(CategoryRequest $request, string $uuid): JsonResponse
    {
        $category = FinancialCategory::query()->where('uuid', $uuid)->firstOrFail();

        return response()->json(['data' => $this->registry->update($category, $request->payload(), $request->user())->summary()]);
    }

    public function costCenters(): JsonResponse
    {
        return response()->json(['data' => CostCenter::query()->orderBy('code')->get()->map(fn (CostCenter $c) => $c->summary())->all()]);
    }

    public function storeCostCenter(CostCenterRequest $request): JsonResponse
    {
        $center = $this->registry->create(new CostCenter, $request->payload(), $request->user());

        return response()->json(['data' => $center->refresh()->summary()], 201);
    }

    public function updateCostCenter(CostCenterRequest $request, string $uuid): JsonResponse
    {
        $center = CostCenter::query()->where('uuid', $uuid)->firstOrFail();

        return response()->json(['data' => $this->registry->update($center, $request->payload(), $request->user())->summary()]);
    }

    public function paymentMethods(): JsonResponse
    {
        return response()->json(['data' => PaymentMethod::query()->orderBy('name')->get()->map(fn (PaymentMethod $m) => $m->summary())->all()]);
    }

    public function storePaymentMethod(PaymentMethodRequest $request): JsonResponse
    {
        $method = $this->registry->create(new PaymentMethod, $request->payload(), $request->user());

        return response()->json(['data' => $method->refresh()->summary()], 201);
    }

    public function updatePaymentMethod(PaymentMethodRequest $request, string $uuid): JsonResponse
    {
        $method = PaymentMethod::query()->where('uuid', $uuid)->firstOrFail();

        return response()->json(['data' => $this->registry->update($method, $request->payload(), $request->user())->summary()]);
    }

    /**
     * Listas dos formulários, para quem cuida do financeiro não precisar das permissões de cada cadastro. Só nomes e
     * identificadores; obras e contratos seguem a visibilidade de cada módulo.
     */
    public function options(Request $request, ProjectAccess $projects, ContractAccess $contracts): JsonResponse
    {
        $companies = Company::query()->with('addresses')->orderBy('legal_name')->get();
        $companyUuid = $companies->pluck('uuid', 'id');
        $visibleProjects = $this->access->projectsFor($request->user())->orderBy('code')->get();
        $projectUuid = $visibleProjects->pluck('uuid', 'id');
        $suppliers = Supplier::query()->where('status', 'active')->orderBy('legal_name')->get();
        $customers = Customer::query()->where('status', 'active')->orderBy('name')->get();
        $supplierUuid = $suppliers->pluck('uuid', 'id');
        $customerUuid = $customers->pluck('uuid', 'id');

        return response()->json(['data' => [
            'companies' => $companies->map(function (Company $c) {
                $address = $c->addresses->firstWhere('kind', 'main');

                return ['uuid' => $c->uuid, 'name' => $c->trade_name ?: $c->legal_name, 'state' => $address?->state, 'city' => $address?->city];
            })->all(),
            'suppliers' => $suppliers->map(fn (Supplier $s) => ['uuid' => $s->uuid, 'name' => $s->trade_name ?: $s->legal_name, 'company_uuid' => $companyUuid[$s->company_id] ?? null])->all(),
            'customers' => $customers->map(fn (Customer $c) => ['uuid' => $c->uuid, 'name' => $c->name, 'company_uuid' => $companyUuid[$c->company_id] ?? null])->all(),
            'projects' => $visibleProjects->map(fn (Project $p) => ['uuid' => $p->uuid, 'code' => $p->code, 'name' => $p->name, 'company_uuid' => $companyUuid[$p->company_id] ?? null])->all(),
            'contracts' => $contracts->visible(Contract::query(), $request->user())->whereNotIn('status', ['draft', 'canceled'])->orderBy('code')->get()
                ->map(fn (Contract $c) => ['uuid' => $c->uuid, 'code' => $c->code, 'kind' => $c->kind, 'project_uuid' => $projectUuid[$c->project_id] ?? null,
                    'party_uuid' => $c->kind === 'supplier' ? ($supplierUuid[$c->supplier_id] ?? null) : ($customerUuid[$c->customer_id] ?? null)])->all(),
        ]]);
    }

    /** @return array<string, mixed> */
    private function account(FinancialAccount $account, ?string $balance = null): array
    {
        $account->loadMissing('company');

        return [
            'uuid' => $account->uuid,
            'name' => $account->name,
            'kind' => $account->kind,
            'status' => $account->status,
            'opening_balance' => (string) $account->opening_balance,
            'opening_date' => $account->opening_date->toDateString(),
            'balance' => $balance,
            'account_number' => $account->account_number,
            'branch' => $account->bankBranch?->summary(),
            'company' => ['uuid' => $account->company->uuid, 'name' => $account->company->trade_name ?: $account->company->legal_name],
        ];
    }
}
