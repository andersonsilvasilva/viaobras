<?php

namespace App\Modules\Overview\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\ConstructionDiary;
use App\Models\FinancialTransaction;
use App\Models\InventoryBalance;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Budgets\Services\BudgetAccess;
use App\Modules\Budgets\Services\SCurve;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Diary\Services\DiaryAccess;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\FinanceSummary;
use App\Modules\Hr\Services\Timesheet;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Stock\Services\StockAccess;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Supplies\Services\PurchasingAccess;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Dashboard avançado (ASSINATURAS_DASHBOARD_MODELO.md, parte B): disponível do plano Pro em diante (organização sem
 * plano vê tudo). Só usa o que o sistema já registra, com a mesma permissão e o mesmo acesso por obra de cada módulo;
 * sem a permissão, o bloco vem `null`.
 *
 * O período vale para o que é fluxo (entradas, saídas, custos, atividades, diárias). O quadro das obras, a curva S,
 * o caixa previsto, os pedidos e o estoque são a posição de hoje.
 */
final class AdvancedDashboardService
{
    private const TOP = 8;

    private const SUPPLIERS = 5;

    /** Máximo de meses na curva S (os mais recentes). */
    private const CURVE_MONTHS = 36;

    /** Diferença, em pontos percentuais, a partir da qual o semáforo fica amarelo ou vermelho. */
    private const WARNING_GAP = 5;

    private const DANGER_GAP = 15;

    private const OPEN_ORDERS = ['pending', 'approved', 'issued', 'partially_received'];

    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly BudgetAccess $budgets,
        private readonly FinanceAccess $finance,
        private readonly FinanceSummary $summary,
        private readonly PurchasingAccess $purchasing,
        private readonly StockAccess $stock,
        private readonly DiaryAccess $diaries,
        private readonly Timesheet $timesheet,
        private readonly SCurve $curve,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user, ?string $from, ?string $to, ?string $projectUuid): array
    {
        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->idOrFail());
        if ($tenant->plan !== null && config("viaobras.plans.{$tenant->plan}.advanced_dashboard", true) === false) {
            return ['available' => false];
        }

        $today = LocalDay::today();
        $to ??= $today;
        $from ??= CarbonImmutable::parse($to)->startOfMonth()->subMonthsNoOverflow(2)->toDateString();
        // período anterior: o mesmo número de dias, imediatamente antes
        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        $previousTo = CarbonImmutable::parse($from)->subDay()->toDateString();
        $previousFrom = CarbonImmutable::parse($from)->subDays($days)->toDateString();

        $canProjects = $user->can('projects.view') || $user->can('projects.manage');
        $project = $projectUuid === null ? null : $this->visibleProjects($user)->where('projects.uuid', $projectUuid)->first(['id', 'uuid']);
        abort_if($projectUuid !== null && $project === null, 404);
        $projectId = $project?->id;

        return [
            'available' => true,
            'date' => $today,
            'from' => $from,
            'to' => $to,
            'previous' => ['from' => $previousFrom, 'to' => $previousTo],
            'options' => $canProjects
                ? $this->visibleProjects($user)->where('status', '!=', 'canceled')->orderBy('code')->get(['uuid', 'code', 'name'])
                    ->map(fn (Project $p) => ['uuid' => $p->uuid, 'code' => $p->code, 'name' => $p->name])->all()
                : [],
            'comparison' => $this->comparison($user, [$from, $to], [$previousFrom, $previousTo], $projectId),
            'projects' => $canProjects ? $this->projectBoard($user, $today, $projectId) : null,
            'curve' => $user->can('finance.view') && $user->can('budgets.view') ? $this->sCurve($user, $today, $projectId) : null,
            'forecast' => $user->can('finance.view') && ($projectId !== null || $this->finance->seesWholeOrganization($user))
                ? $this->forecast($user, $today, $projectId) : null,
            'costs' => $user->can('finance.view') ? $this->costs($user, $from, $to, $projectId) : null,
            'orders' => $user->can('supplies.view') ? $this->orders($user, $projectId) : null,
            'stock' => $user->can('stock.view') ? $this->stockValue($user, $projectId) : null,
            'labor' => $user->can('hr.view') ? $this->labor($user, $from, $to, $projectUuid) : null,
        ];
    }

    /** @return Builder<Project> */
    private function visibleProjects(User $user): Builder
    {
        return $this->projects->visible(Project::query(), $user);
    }

    /** @return Builder<AccountPayable> */
    private function payables(User $user, ?int $projectId): Builder
    {
        return $this->finance->visible(AccountPayable::query(), $user)->where('accounts_payable.status', '!=', 'canceled')
            ->when($projectId !== null, fn (Builder $q) => $q->where('accounts_payable.project_id', $projectId));
    }

    /**
     * @param  array{string, string}  $current
     * @param  array{string, string}  $previous
     * @return array<string, array{current: string|int, previous: string|int}|null>
     */
    private function comparison(User $user, array $current, array $previous, ?int $projectId): array
    {
        $cashNow = $user->can('finance.view') ? $this->cash($user, $current, $projectId) : null;
        $cashBefore = $cashNow === null ? null : $this->cash($user, $previous, $projectId);
        $pair = fn (callable $of) => ['current' => $of($current), 'previous' => $of($previous)];

        return [
            'cash_in' => $cashNow === null ? null : ['current' => $cashNow['in'], 'previous' => $cashBefore['in']],
            'cash_out' => $cashNow === null ? null : ['current' => $cashNow['out'], 'previous' => $cashBefore['out']],
            'tasks_completed' => $user->can('schedules.view') ? $pair(fn (array $p) => $this->tasks($user, $projectId)
                ->where('schedule_tasks.percent_complete', '>=', 100)
                ->whereDate('schedule_tasks.actual_end', '>=', $p[0])->whereDate('schedule_tasks.actual_end', '<=', $p[1])->count()) : null,
            'diaries' => $user->can('diary.view') ? $pair(fn (array $p) => $this->diaries->visible(ConstructionDiary::query(), $user)
                ->whereIn('status', Timesheet::STATUSES)
                ->when($projectId !== null, fn (Builder $q) => $q->where('project_id', $projectId))
                ->whereDate('diary_date', '>=', $p[0])->whereDate('diary_date', '<=', $p[1])->count()) : null,
        ];
    }

    /**
     * Dinheiro que entrou e saiu no período, pelos títulos que a pessoa vê; o estorno abate o movimento original.
     *
     * @param  array{string, string}  $period
     * @return array{in: string, out: string}
     */
    private function cash(User $user, array $period, ?int $projectId): array
    {
        $titles = fn (Builder $query) => $this->finance->visible($query, $user)
            ->when($projectId !== null, fn (Builder $q) => $q->where('project_id', $projectId))->select('id');

        $rows = FinancialTransaction::query()
            ->whereDate('occurred_on', '>=', $period[0])->whereDate('occurred_on', '<=', $period[1])
            ->where(fn (Builder $q) => $q->whereIn('payable_id', $titles(AccountPayable::query()))->orWhereIn('receivable_id', $titles(AccountReceivable::query())))
            ->get(['kind', 'direction', 'amount']);

        $totals = ['in' => '0', 'out' => '0'];
        foreach ($rows as $row) {
            $reversal = $row->kind === 'reversal';
            $side = ($row->direction === 'in') !== $reversal ? 'in' : 'out';
            $totals[$side] = Dec::add($totals[$side], ($reversal ? '-' : '').$row->amount);
        }

        return ['in' => Dec::round($totals['in']), 'out' => Dec::round($totals['out'])];
    }

    /** @return Builder<ScheduleTask> */
    private function tasks(User $user, ?int $projectId): Builder
    {
        return ScheduleTask::query()
            ->join('schedules', fn ($join) => $join->on('schedules.id', '=', 'schedule_tasks.schedule_id')->on('schedules.tenant_id', '=', 'schedule_tasks.tenant_id'))
            ->whereIn('schedules.project_id', $this->visibleProjects($user)->when($projectId !== null, fn (Builder $q) => $q->whereKey($projectId))->select('projects.id'))
            ->where('schedule_tasks.kind', '!=', 'summary');
    }

    /**
     * Quadro das obras abertas, com semáforo de prazo (planejado × realizado) e de custo (financeiro × físico).
     *
     * @return list<array<string, mixed>>
     */
    private function projectBoard(User $user, string $today, ?int $projectId): array
    {
        $projects = $this->visibleProjects($user)->whereIn('status', Project::ACTIVE)
            ->when($projectId !== null, fn (Builder $q) => $q->whereKey($projectId))->orderBy('code')->get();
        $progress = $user->can('schedules.view') ? $this->scheduleProgress($user, $today, $projectId) : collect();
        $money = $user->can('budgets.view') && $user->can('finance.view');
        $budgets = $money ? $this->approvedVersions($user, $projectId)->groupBy(fn (BudgetVersion $v) => $v->budget->project_id)
            ->map(fn (Collection $versions) => $versions->reduce(fn (string $sum, BudgetVersion $v) => Dec::add($sum, (string) ($v->totals_snapshot['final_price'] ?? '0')), '0')) : collect();
        $spent = $money ? $this->payables($user, $projectId)->whereNotNull('project_id')
            ->selectRaw('project_id, sum(amount + interest + penalty - discount) as total')->groupBy('project_id')->pluck('total', 'project_id') : collect();

        return $projects->map(function (Project $p) use ($today, $progress, $money, $budgets, $spent) {
            $planned = $progress->get($p->id)['planned'] ?? null;
            $physical = $progress->get($p->id)['actual'] ?? (float) $p->progress;
            $end = $p->expected_end_date?->toDateString();
            $late = $p->status === 'delayed' || ($end !== null && $end < $today);
            $budget = $budgets->has($p->id) ? Dec::round($budgets->get($p->id)) : null;
            $actual = $money ? Dec::round((string) ($spent->get($p->id) ?? '0')) : null;
            $financial = $budget !== null && (float) $budget > 0 ? round((float) $actual / (float) $budget * 100, 1) : null;

            return [
                'uuid' => $p->uuid,
                'code' => $p->code,
                'name' => $p->name,
                'status' => $p->status,
                'expected_end_date' => $end,
                'planned_percent' => $planned,
                'physical_percent' => $physical,
                'budget' => $budget,
                'actual' => $actual,
                'financial_percent' => $financial,
                'deadline' => match (true) {
                    $late => 'danger',
                    $planned !== null => $this->light($planned - $physical),
                    $end !== null => 'ok',
                    default => null,
                },
                'cost' => match (true) {
                    $financial === null => null,
                    $financial > 100 => 'danger',
                    default => $this->light($financial - $physical),
                },
            ];
        })->all();
    }

    private function light(float $gap): string
    {
        return $gap > self::DANGER_GAP ? 'danger' : ($gap > self::WARNING_GAP ? 'warning' : 'ok');
    }

    /**
     * % planejado até hoje e % realizado de cada obra, pelas atividades do cronograma, ponderados pela duração
     * (marcos não pesam). O planejado cresce por igual entre o início e o término da atividade.
     *
     * @return Collection<int, array{planned: float, actual: float}>
     */
    private function scheduleProgress(User $user, string $today, ?int $projectId): Collection
    {
        $now = CarbonImmutable::parse($today);

        return $this->tasks($user, $projectId)->where('schedule_tasks.kind', 'task')
            ->whereNotNull('schedule_tasks.planned_start')->whereNotNull('schedule_tasks.planned_end')
            ->get(['schedules.project_id', 'schedule_tasks.planned_start', 'schedule_tasks.planned_end', 'schedule_tasks.duration_days', 'schedule_tasks.percent_complete'])
            ->groupBy('project_id')
            ->map(function (Collection $tasks) use ($now) {
                $weight = $planned = $actual = 0.0;
                foreach ($tasks as $task) {
                    $w = max((int) $task->duration_days, 1);
                    $start = CarbonImmutable::parse($task->planned_start);
                    $total = (int) $start->diffInDays(CarbonImmutable::parse($task->planned_end)) + 1;
                    $elapsed = $now->lessThan($start) ? 0 : min((int) $start->diffInDays($now) + 1, $total);
                    $weight += $w;
                    $planned += $w * $elapsed / $total * 100;
                    $actual += $w * (float) $task->percent_complete;
                }

                return ['planned' => round($planned / $weight, 1), 'actual' => round($actual / $weight, 1)];
            });
    }

    /** Versões aprovadas vigentes dos orçamentos de obra que a pessoa vê. @return Collection<int, BudgetVersion> */
    private function approvedVersions(User $user, ?int $projectId): Collection
    {
        $budgets = $this->budgets->visible(Budget::query(), $user)->where('budgets.status', '!=', 'archived')->whereNotNull('project_id')
            ->when($projectId !== null, fn (Builder $q) => $q->where('budgets.project_id', $projectId))->select('budgets.id');

        return BudgetVersion::query()->where('status', 'approved')->whereIn('budget_id', $budgets)->with('budget:id,project_id')->get();
    }

    /**
     * Curva S de todas as obras: custo previsto pelo cronograma (orçamento aprovado) × custo lançado em contas a
     * pagar das MESMAS obras, acumulados mês a mês. O lançado para no mês atual.
     *
     * @return list<array{month: string, planned: string, actual: string|null}>
     */
    private function sCurve(User $user, string $today, ?int $projectId): array
    {
        $planned = [];
        $projects = [];
        foreach ($this->approvedVersions($user, $projectId) as $version) {
            $points = $this->curve->for($version)['points'];
            if ($points === []) {
                continue;
            }
            $projects[] = $version->budget->project_id;
            $previous = '0';
            foreach ($points as $point) {
                $month = substr($point['date'], 0, 7);
                $planned[$month] = Dec::add($planned[$month] ?? '0', Dec::sub($point['value'], $previous));
                $previous = $point['value'];
            }
        }
        if ($planned === []) {
            return [];
        }

        $actual = [];
        foreach ($this->payables($user, null)->whereIn('project_id', array_unique($projects))->get(['issue_date', 'amount', 'interest', 'penalty', 'discount']) as $title) {
            $month = $title->issue_date->format('Y-m');
            $actual[$month] = Dec::add($actual[$month] ?? '0', Dec::sub(Dec::add((string) $title->amount, (string) $title->interest, (string) $title->penalty), (string) $title->discount));
        }

        $current = substr($today, 0, 7);
        $months = [...array_keys($planned), ...array_keys($actual)];
        $last = max($months);
        $series = [];
        $sumPlanned = $sumActual = '0';
        for ($month = CarbonImmutable::parse(min($months).'-01'); $month->format('Y-m') <= $last; $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $sumPlanned = Dec::add($sumPlanned, $planned[$key] ?? '0');
            $sumActual = Dec::add($sumActual, $actual[$key] ?? '0');
            $series[] = ['month' => $key, 'planned' => Dec::round($sumPlanned), 'actual' => $key <= $current ? Dec::round($sumActual) : null];
        }

        return array_slice($series, -self::CURVE_MONTHS);
    }

    /**
     * Caixa previsto pelos títulos em aberto, acumulado até 30, 60 e 90 dias. O vencido fica à parte e não entra no
     * saldo projetado. Saldo só para a organização inteira (sem filtro de obra).
     *
     * @return array<string, mixed>
     */
    private function forecast(User $user, string $today, ?int $projectId): array
    {
        $open = fn (Builder $query) => $this->finance->visible($query, $user)->unsettled()
            ->when($projectId !== null, fn (Builder $q) => $q->where('project_id', $projectId))->get();
        $in = $open(AccountReceivable::query());
        $out = $open(AccountPayable::query());
        $balance = $projectId === null ? Dec::round(Dec::add('0', ...array_values($this->summary->balances()))) : null;
        $sum = fn (Collection $titles, callable $when) => Dec::round(Dec::add('0', ...$titles->filter(fn ($t) => $when($t->due_date->toDateString()))->map->balance()->values()->all()));

        $periods = array_map(function (int $days) use ($today, $in, $out, $balance, $sum) {
            $limit = CarbonImmutable::parse($today)->addDays($days)->toDateString();
            $due = fn (string $date) => $date >= $today && $date <= $limit;
            $income = $sum($in, $due);
            $expense = $sum($out, $due);

            return ['days' => $days, 'in' => $income, 'out' => $expense,
                'projected' => $balance === null ? null : Dec::round(Dec::sub(Dec::add($balance, $income), $expense))];
        }, [30, 60, 90]);

        return [
            'balance' => $balance,
            'overdue_in' => $sum($in, fn (string $date) => $date < $today),
            'overdue_out' => $sum($out, fn (string $date) => $date < $today),
            'periods' => $periods,
        ];
    }

    /**
     * Custos lançados (data de emissão no período): por categoria, por obra e maiores fornecedores.
     *
     * @return array<string, mixed>
     */
    private function costs(User $user, string $from, string $to, ?int $projectId): array
    {
        $titles = $this->payables($user, $projectId)->with(['category:id,name', 'project:id,name', 'party:id,legal_name'])
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->get();
        $value = fn (AccountPayable $t) => Dec::sub(Dec::add((string) $t->amount, (string) $t->interest, (string) $t->penalty), (string) $t->discount);
        $total = fn (Collection $rows) => Dec::round(Dec::add('0', ...$rows->map($value)->values()->all()));
        $rank = fn (Collection $rows, callable $name) => $rows->groupBy($name)
            ->map(fn (Collection $group, string $label) => ['name' => $label, 'value' => $total($group)])
            ->sortByDesc(fn (array $row) => (float) $row['value'])->values();

        $categories = $rank($titles, fn (AccountPayable $t) => $t->category?->name ?? 'Sem categoria');
        if ($categories->count() > self::TOP) {
            $others = Dec::round(Dec::add('0', ...$categories->slice(self::TOP)->pluck('value')->values()->all()));
            $categories = $categories->take(self::TOP)->push(['name' => 'Outros', 'value' => $others]);
        }

        return [
            'total' => $total($titles),
            'by_category' => $categories->all(),
            'by_project' => $rank($titles, fn (AccountPayable $t) => $t->project?->name ?? 'Sem obra')->take(self::TOP)->all(),
            'suppliers' => $rank($titles->whereNotNull('supplier_id'), fn (AccountPayable $t) => $t->party?->legal_name ?? '—')->take(self::SUPPLIERS)->all(),
        ];
    }

    /** @return array{count: int, value: string} */
    private function orders(User $user, ?int $projectId): array
    {
        $orders = $this->purchasing->visible(PurchaseOrder::query(), $user)->whereIn('status', self::OPEN_ORDERS)
            ->when($projectId !== null, fn (Builder $q) => $q->where('purchase_orders.project_id', $projectId))->get(['total_value']);

        return ['count' => $orders->count(), 'value' => Dec::round(Dec::add('0', ...$orders->map(fn ($o) => (string) $o->total_value)->all()))];
    }

    /** Valor do estoque pelo custo médio; com obra escolhida, só os depósitos dela. */
    private function stockValue(User $user, ?int $projectId): string
    {
        $warehouses = $this->stock->visible(Warehouse::query(), $user)
            ->when($projectId !== null, fn (Builder $q) => $q->where('warehouses.project_id', $projectId))->select('warehouses.id');

        return Dec::round(InventoryBalance::query()->whereIn('warehouse_id', $warehouses)->get(['quantity', 'average_cost'])
            ->reduce(fn (string $sum, InventoryBalance $b) => Dec::add($sum, bcmul((string) $b->quantity, (string) $b->average_cost, 4)), '0'));
    }

    /** @return array{days: int, total: string} */
    private function labor(User $user, string $from, string $to, ?string $projectUuid): array
    {
        $totals = $this->timesheet->report($user, $from, $to, $projectUuid)['totals'];

        return ['days' => (int) $totals['days'], 'total' => $totals['total']];
    }
}
