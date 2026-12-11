<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\HrPayment;
use App\Models\HrPaymentItem;
use App\Models\Project;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Hr\Http\Requests\PaymentRequest;
use App\Modules\Hr\Services\MonthAbsences;
use App\Modules\Hr\Services\Payments;
use App\Modules\Hr\Services\Timesheet;
use App\Modules\Projects\Services\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** RH: pagamentos de pessoal. */
class PaymentController extends Controller
{
    public function __construct(private readonly Payments $payments) {}

    public function index(): JsonResponse
    {
        $list = HrPayment::query()->with(['creator:id,name', 'approver:id,name'])->withSum('items as total', 'amount')
            ->orderByDesc('paid_on')->orderByDesc('id')->limit(500)->get();

        return response()->json(['data' => $list->map(fn (HrPayment $p) => $this->header($p))->all()]);
    }

    public function show(string $uuid): JsonResponse
    {
        $payment = $this->find($uuid)->load(['creator:id,name', 'approver:id,name', 'items.employee', 'items.allocations.project:id,uuid,name']);
        $payment->setAttribute('total', Dec::add('0', ...$payment->items->map(fn (HrPaymentItem $i) => (string) $i->amount)->all()));

        return response()->json(['data' => [
            ...$this->header($payment),
            'items' => $payment->items->sortBy(fn (HrPaymentItem $i) => $i->employee->name)->values()->map(fn (HrPaymentItem $i) => [
                'employee' => $i->employee->name,
                'amount' => (string) $i->amount,
                'allocations' => $i->allocations->map(fn ($a) => ['project' => $a->project->name, 'amount' => (string) $a->amount])->all(),
            ])->all(),
        ]]);
    }

    /** Pessoas para um pagamento novo, com o que o sistema já sabe de cada uma no mês. */
    public function prefill(Request $request, Timesheet $timesheet, ProjectAccess $projects, MonthAbsences $monthAbsences): JsonResponse
    {
        $month = $request->validate(['competence' => ['required', 'date_format:Y-m']], attributes: ['competence' => 'competência'])['competence'];
        $first = Carbon::createFromFormat('Y-m-d', "{$month}-01");
        $report = $timesheet->report($request->user(), $first->toDateString(), $first->copy()->endOfMonth()->toDateString(), null);
        $totals = array_column($report['employees'], 'total', 'uuid');
        $overtime = array_column($report['employees'], 'overtime', 'uuid');
        $worked = [];
        foreach ($report['daily'] as $d) {
            $worked[$d['employee_uuid']][$d['project_uuid']] = true;
        }

        $employees = Employee::query()->whereNull('terminated_at')->orderBy('name')->get();
        $absences = $monthAbsences->count($first->toDateString(), $first->copy()->endOfMonth()->toDateString());

        return response()->json(['data' => [
            'employees' => $employees->map(function (Employee $e) use ($absences, $totals, $overtime, $worked) {
                $days = $absences[$e->id] ?? ['unexcused' => 0, 'excused' => 0, 'pending' => 0];
                $salary = $e->base_salary === null ? null : (string) $e->base_salary;
                // salário ÷ 30 por falta não abonada, sem passar do salário
                $discount = $salary === null ? '0' : Dec::round(bcdiv(bcmul($salary, (string) min($days['unexcused'], 30), 8), '30', 8));
                // a diária da falta abonada é paga como a de um dia trabalhado
                $excused = Dec::round(bcmul((string) ($e->daily_rate ?? '0'), (string) $days['excused'], 6));
                $diary = $totals[$e->uuid] ?? null;
                if (Dec::cmp($excused, '0') === 1) {
                    $diary = Dec::round(Dec::add($diary ?? '0', $excused));
                }

                return [
                    'uuid' => $e->uuid, 'name' => $e->name, 'bank_name' => $e->bank_name, 'receives_advance' => (bool) $e->receives_advance,
                    'base_salary' => $salary,
                    'absences' => $days,
                    'salary_discount' => Dec::round($discount),
                    'diary_excused' => $excused,
                    'diary_total' => $diary,
                    'diary_overtime' => $overtime[$e->uuid] ?? null,
                    'project_uuids' => array_keys($worked[$e->uuid] ?? []),
                ];
            })->all(),
            'projects' => $projects->visible(Project::query(), $request->user())->orderBy('name')->get(['uuid', 'name'])->map(fn ($p) => ['uuid' => $p->uuid, 'name' => $p->name])->all(),
        ]]);
    }

    /** Quanto cada pessoa recebeu no mês, por tipo (só pagamentos finalizados). */
    public function byEmployee(Request $request): JsonResponse
    {
        $month = $request->validate(['competence' => ['required', 'date_format:Y-m']], attributes: ['competence' => 'competência'])['competence'];
        $items = HrPaymentItem::query()->with('employee')
            ->whereIn('payment_id', HrPayment::query()->where('status', 'finalized')->whereDate('competence', "{$month}-01")->select('id'))->get();
        $types = HrPayment::query()->whereIn('id', $items->pluck('payment_id'))->pluck('type', 'id');

        $rows = [];
        foreach ($items as $item) {
            $row = $rows[$item->employee_id] ?? ['uuid' => $item->employee->uuid, 'name' => $item->employee->name, 'values' => [], 'total' => '0'];
            $type = $types[$item->payment_id];
            $row['values'][$type] = Dec::round(Dec::add($row['values'][$type] ?? '0', (string) $item->amount));
            $row['total'] = Dec::round(Dec::add($row['total'], (string) $item->amount));
            $rows[$item->employee_id] = $row;
        }

        return response()->json(['data' => collect($rows)->sortBy('name')->values()->map(fn (array $r) => [...$r, 'values' => (object) $r['values']])->all()]);
    }

    public function store(PaymentRequest $request): JsonResponse
    {
        $payment = $this->payments->create($request->user(), $request->validated());

        return response()->json(['data' => ['uuid' => $payment->uuid]], 201);
    }

    public function finalize(Request $request, string $uuid): JsonResponse
    {
        $this->payments->finalize($request->user(), $this->find($uuid));

        return response()->json(null, 204);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $this->payments->cancel($request->user(), $this->find($uuid));

        return response()->json(null, 204);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $this->payments->delete($request->user(), $this->find($uuid));

        return response()->json(null, 204);
    }

    private function find(string $uuid): HrPayment
    {
        return HrPayment::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function header(HrPayment $p): array
    {
        return [
            'uuid' => $p->uuid, 'paid_on' => $p->paid_on->toDateString(), 'competence' => $p->competence->format('Y-m'), 'type' => $p->type,
            'status' => $p->status, 'created_by' => $p->creator?->name, 'approved_by' => $p->approver?->name, 'total' => Dec::round((string) ($p->total ?? '0')),
        ];
    }
}
