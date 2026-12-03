<?php

namespace App\Modules\Contracts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractItem;
use App\Models\FinancialCategory;
use App\Models\Measurement;
use App\Models\MeasurementItem;
use App\Models\MeasurementStatusHistory;
use App\Models\User;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Contracts\Http\Requests\MeasurementRequest;
use App\Modules\Contracts\Services\ContractAccess;
use App\Modules\Contracts\Services\MeasurementBilling;
use App\Modules\Contracts\Services\MeasurementService;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Medições (Fase 5B). Duas camadas: permissão `measurements.*` e o acesso ao contrato (obra, D-P56). Medição de
 * contrato que a pessoa não vê → 404.
 */
class MeasurementController extends Controller
{
    public function __construct(
        private readonly MeasurementService $measurements,
        private readonly MeasurementBilling $billing,
        private readonly ContractAccess $access,
        private readonly FinanceAccess $finance,
    ) {}

    public function index(Request $request, string $uuid): JsonResponse
    {
        $contract = $this->contract($request, $uuid);
        $rows = Measurement::query()->where('contract_id', $contract->id)->with(['payable', 'receivable'])->orderByDesc('number')->get();
        $measured = '0';
        foreach ($rows->where('status', 'approved') as $row) {
            $measured = Dec::add($measured, (string) $row->gross_value);
        }

        return response()->json([
            'data' => $rows->map(fn (Measurement $m) => $this->header($m)),
            'meta' => [
                'contract_value' => (string) $contract->current_value,
                'measured_value' => Dec::round($measured),
                'balance' => Dec::round(Dec::sub((string) $contract->current_value, $measured)),
                'abilities' => ['create' => $contract->status === 'active' && $this->canWrite($request->user(), $contract)
                    && $rows->whereIn('status', Measurement::OPEN)->isEmpty()],
            ],
        ]);
    }

    public function store(MeasurementRequest $request, string $uuid): JsonResponse
    {
        $contract = $this->contract($request, $uuid);
        $this->assertWrite($request->user(), $contract);

        return $this->respond($request, $this->measurements->create($contract, $request->validated(), $request->user()), 201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $uuid));
    }

    public function update(MeasurementRequest $request, string $uuid): JsonResponse
    {
        $measurement = $this->find($request, $uuid);
        $this->assertWrite($request->user(), $measurement->contract);

        return $this->respond($request, $this->measurements->update($measurement, $request->validated(), $request->user()));
    }

    public function items(MeasurementRequest $request, string $uuid): JsonResponse
    {
        $measurement = $this->find($request, $uuid);
        $this->assertWrite($request->user(), $measurement->contract);

        return $this->respond($request, $this->measurements->setQuantities($measurement, $request->validated('items')));
    }

    public function workflow(MeasurementRequest $request, string $uuid, string $action): JsonResponse
    {
        $measurement = $this->find($request, $uuid);
        $permission = in_array($action, ['approve', 'reject'], true) ? 'measurements.approve' : 'measurements.manage';
        if (! $request->user()->can($permission) || ! $this->access->onProject($request->user(), $measurement->contract, 'edit')) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para esta ação nesta medição.');
        }

        return $this->respond($request, $this->measurements->run($measurement, $action, $request->user(), $request->validated('reason')));
    }

    public function title(MeasurementRequest $request, string $uuid): JsonResponse
    {
        $measurement = $this->find($request, $uuid);
        if (! $this->finance->canAct($request->user(), 'finance.manage', $measurement->contract->project_id)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para lançar no Financeiro.');
        }
        $data = $request->payload();
        $this->billing->bill($measurement, $data['due_date'], $data['category_id'] ?? null, $request->user());

        return $this->respond($request, $measurement->refresh(), 201);
    }

    // ------------------------------------------------------------ apoio

    private function contract(Request $request, string $uuid): Contract
    {
        $contract = Contract::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->allows($request->user(), $contract, 'view')) {
            throw ApiException::notFound();
        }

        return $contract;
    }

    private function find(Request $request, string $uuid): Measurement
    {
        $measurement = Measurement::query()->where('uuid', $uuid)->with('contract')->firstOrFail();
        if (! $this->access->allows($request->user(), $measurement->contract, 'view')) {
            throw ApiException::notFound();
        }

        return $measurement;
    }

    private function canWrite(User $user, Contract $contract): bool
    {
        return $user->can('measurements.manage') && $this->access->onProject($user, $contract, 'edit');
    }

    private function assertWrite(User $user, Contract $contract): void
    {
        if (! $this->canWrite($user, $contract)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para esta ação nesta medição.');
        }
    }

    private function header(Measurement $m): array
    {
        $title = $this->billing->title($m);

        return [
            'uuid' => $m->uuid, 'number' => $m->number, 'status' => $m->status,
            'period_start' => $m->period_start->toDateString(), 'period_end' => $m->period_end->toDateString(),
            'gross_value' => (string) $m->gross_value, 'retention_percent' => (string) $m->retention_percent,
            'retention_value' => (string) $m->retention_value, 'net_value' => (string) $m->net_value,
            'billed' => $title !== null && $title->status !== 'canceled',
        ];
    }

    /** Boletim: todos os itens do contrato, com contratado, anterior, este período e acumulado. */
    private function respond(Request $request, Measurement $measurement, int $status = 200): JsonResponse
    {
        $measurement = $measurement->fresh(['contract.project', 'creator', 'submitter', 'payable', 'receivable']);
        $contract = $measurement->contract;
        $user = $request->user();
        $lines = MeasurementItem::query()->where('measurement_id', $measurement->id)->get()->keyBy('contract_item_id');
        $approved = $this->measurements->approvedQuantities($contract->id, $measurement->number);

        $items = ContractItem::query()->where('contract_id', $contract->id)->orderBy('sort_order')->orderBy('id')->get()
            ->map(function (ContractItem $item) use ($lines, $approved) {
                $line = $lines->get($item->id);
                $previous = $line ? (string) $line->quantity_previous : Dec::add($approved[$item->id] ?? '0', '0');
                $period = $line ? (string) $line->quantity_period : '0';

                return [
                    'contract_item_id' => $item->id, 'code' => $item->code, 'description' => $item->description, 'unit_code' => $item->unit_code,
                    'unit_price' => (string) $item->unit_price, 'contracted' => (string) $item->quantity,
                    'previous' => bcadd($previous, '0', 4), 'period' => bcadd($period, '0', 4),
                    'accumulated' => bcadd($previous, $period, 4), 'value' => $line ? (string) $line->value : '0.00',
                ];
            });

        $title = $this->billing->title($measurement);
        $billed = $title !== null && $title->status !== 'canceled';
        $writes = $this->canWrite($user, $contract);
        $decides = $user->can('measurements.approve') && $this->access->onProject($user, $contract, 'edit');

        return response()->json(['data' => $this->header($measurement) + [
            'notes' => $measurement->notes,
            'contract' => $contract->only(['uuid', 'code', 'kind', 'status']),
            'project' => $contract->project?->only(['uuid', 'code', 'name']),
            'created_by' => $measurement->creator?->only(['uuid', 'name']),
            'submitted_by' => $measurement->submitter?->only(['uuid', 'name']),
            'title' => $billed ? ['uuid' => $title->uuid, 'direction' => $measurement->receivable_id ? 'receivables' : 'payables', 'status' => $title->status] : null,
            'items' => $items,
            'categories' => $user->can('finance.manage')
                ? FinancialCategory::query()->where('kind', $contract->kind === 'customer' ? 'income' : 'expense')->where('status', 'active')
                    ->orderBy('name')->get(['uuid', 'name'])->map->only(['uuid', 'name'])
                : [],
            'history' => MeasurementStatusHistory::query()->where('measurement_id', $measurement->id)->with('changer:id,uuid,name')
                ->orderByDesc('changed_at')->orderByDesc('id')->get()
                ->map(fn ($h) => ['from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason,
                    'at' => $h->changed_at?->toIso8601String(), 'by' => $h->changer?->only(['uuid', 'name'])]),
            'abilities' => [
                'edit' => $writes && $measurement->status === 'draft' && $contract->status === 'active',
                'submit' => $writes && $measurement->status === 'draft' && $contract->status === 'active',
                'approve' => $decides && $measurement->status === 'submitted' && (int) $measurement->submitted_by !== (int) $user->getKey(),
                'reject' => $decides && $measurement->status === 'submitted',
                'reopen' => $writes && $measurement->status === 'rejected',
                'cancel' => $writes && in_array($measurement->status, ['draft', 'rejected'], true),
                'bill' => $measurement->status === 'approved' && ! $billed && Dec::cmp((string) $measurement->net_value, '0') > 0
                    && $this->finance->canAct($user, 'finance.manage', $contract->project_id),
            ],
        ]], $status);
    }
}
