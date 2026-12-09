<?php

namespace App\Modules\Overview\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Modules\Budgets\Services\BudgetAccess;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gráficos e listas do painel (Visão geral), só com dados reais e na mesma visibilidade de cada módulo:
 *  - orçado × realizado por obra: preço final do orçamento aprovado × contas a pagar não canceladas (budgets.view + finance.view);
 *  - desempenho mensal: atividades do cronograma concluídas por mês (schedules.view);
 *  - distribuição de custos: contas a pagar não canceladas por categoria (finance.view);
 *  - obras recentes, atividades pendentes (vencidas) e últimas movimentações.
 * Sem a permissão do módulo, o bloco vem nulo.
 */
final class OverviewCharts
{
    private const TOP = 8;

    private const MONTHS = 6;

    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly BudgetAccess $budgets,
        private readonly FinanceAccess $finance,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user, string $today): array
    {
        $visible = fn (): Builder => $this->projects->visible(Project::query(), $user);
        $canProjects = $user->can('projects.view') || $user->can('projects.manage');
        $canFinance = $user->can('finance.view');

        $byProject = $canFinance && $user->can('budgets.view') ? $this->budgetVsActual($user, $visible) : null;

        return [
            'budget_vs_actual' => $byProject === null ? null : array_slice($byProject, 0, self::TOP),
            'budget_totals' => $byProject === null ? null : [
                'budget' => array_reduce($byProject, fn (string $sum, array $row) => bcadd($sum, $row['budget'], 2), '0.00'),
                'actual' => array_reduce($byProject, fn (string $sum, array $row) => bcadd($sum, $row['actual'], 2), '0.00'),
            ],
            'monthly_performance' => $user->can('schedules.view') ? $this->monthlyPerformance($visible, $today) : null,
            'cost_distribution' => $canFinance ? $this->costDistribution($user) : null,
            'recent_projects' => $canProjects ? $this->recentProjects($visible) : null,
            'pending_tasks' => $user->can('schedules.view') ? $this->pendingTasks($visible, $today) : null,
            'recent_transactions' => $canFinance ? $this->recentTransactions($user) : null,
        ];
    }

    /** @return list<array{project: string, budget: string, actual: string}> */
    private function budgetVsActual(User $user, callable $visible): array
    {
        $approved = BudgetVersion::query()->where('status', 'approved')
            ->whereIn('budget_id', $this->budgets->visible(Budget::query(), $user)->where('budgets.status', '!=', 'archived')->whereNotNull('project_id')->select('budgets.id'))
            ->with('budget:id,project_id')->get(['id', 'budget_id', 'totals_snapshot']);

        $budgeted = [];
        foreach ($approved as $version) {
            $project = $version->budget->project_id;
            $budgeted[$project] = bcadd($budgeted[$project] ?? '0', (string) ($version->totals_snapshot['final_price'] ?? '0'), 2);
        }
        if ($budgeted === []) {
            return [];
        }

        $projects = $visible()->whereIn('projects.id', array_keys($budgeted))->get(['id', 'code', 'name'])->keyBy('id');
        $actual = $this->finance->visible(AccountPayable::query(), $user)->whereIn('project_id', $projects->keys())->where('status', '!=', 'canceled')
            ->selectRaw('project_id, sum(amount + interest + penalty - discount) as total')->groupBy('project_id')->pluck('total', 'project_id');

        return $projects->map(fn (Project $p) => ['project' => $p->name, 'budget' => $budgeted[$p->id], 'actual' => number_format((float) ($actual[$p->id] ?? 0), 2, '.', '')])
            ->sortByDesc(fn (array $row) => (float) $row['budget'])->values()->all();
    }

    /** @return list<array{month: string, completed: int}> */
    private function monthlyPerformance(callable $visible, string $today): array
    {
        $current = CarbonImmutable::parse($today)->startOfMonth();
        $months = [];
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $months[$current->subMonthsNoOverflow($i)->format('Y-m')] = 0;
        }

        $rows = ScheduleTask::query()
            ->join('schedules', fn ($join) => $join->on('schedules.id', '=', 'schedule_tasks.schedule_id')->on('schedules.tenant_id', '=', 'schedule_tasks.tenant_id'))
            ->whereIn('schedules.project_id', $visible()->select('projects.id'))
            ->where('schedule_tasks.kind', '!=', 'summary')->where('schedule_tasks.percent_complete', '>=', 100)
            ->whereDate('schedule_tasks.actual_end', '>=', $current->subMonthsNoOverflow(self::MONTHS - 1)->toDateString())
            ->get(['schedule_tasks.actual_end']);
        foreach ($rows as $row) {
            $key = CarbonImmutable::parse($row->actual_end)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]++;
            }
        }

        return array_map(fn (string $month, int $completed) => ['month' => $month, 'completed' => $completed], array_keys($months), $months);
    }

    /** @return list<array{name: string, value: string}> */
    private function costDistribution(User $user): array
    {
        $rows = $this->finance->visible(AccountPayable::query(), $user)->where('accounts_payable.status', '!=', 'canceled')
            ->leftJoin('financial_categories', fn ($join) => $join->on('financial_categories.id', '=', 'accounts_payable.category_id')->on('financial_categories.tenant_id', '=', 'accounts_payable.tenant_id'))
            ->selectRaw('coalesce(financial_categories.name, ?) as name, sum(accounts_payable.amount + accounts_payable.interest + accounts_payable.penalty - accounts_payable.discount) as total', ['Sem categoria'])
            ->groupBy('financial_categories.name')->orderByDesc('total')->get();

        $top = $rows->take(5)->map(fn ($r) => ['name' => $r->name, 'value' => number_format((float) $r->total, 2, '.', '')])->all();
        $others = $rows->slice(5)->sum('total');

        return $others > 0 ? [...$top, ['name' => 'Outros', 'value' => number_format((float) $others, 2, '.', '')]] : $top;
    }

    /** @return list<array<string, mixed>> */
    private function recentProjects(callable $visible): array
    {
        return $visible()->orderByDesc('projects.id')->limit(5)->get()
            ->map(fn (Project $p) => ['uuid' => $p->uuid, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status, 'progress' => $p->progress])->all();
    }

    /** @return list<array<string, mixed>> */
    private function pendingTasks(callable $visible, string $today): array
    {
        return ScheduleTask::query()
            ->join('schedules', fn ($join) => $join->on('schedules.id', '=', 'schedule_tasks.schedule_id')->on('schedules.tenant_id', '=', 'schedule_tasks.tenant_id'))
            ->join('projects', 'projects.id', '=', 'schedules.project_id')
            ->whereIn('schedules.project_id', $visible()->whereIn('status', ['planning', 'in_progress', 'paused', 'delayed'])->select('projects.id'))
            ->where('schedule_tasks.kind', '!=', 'summary')->where('schedule_tasks.percent_complete', '<', 100)
            ->whereDate('schedule_tasks.planned_end', '<', $today)
            ->orderBy('schedule_tasks.planned_end')->limit(6)
            ->get(['schedule_tasks.name', 'schedule_tasks.planned_end', 'schedule_tasks.percent_complete', 'projects.uuid as project_uuid', 'projects.name as project_name'])
            ->map(fn ($t) => ['name' => $t->name, 'planned_end' => CarbonImmutable::parse($t->planned_end)->toDateString(), 'percent' => (string) $t->percent_complete,
                'project' => ['uuid' => $t->project_uuid, 'name' => $t->project_name]])->all();
    }

    /** @return list<array<string, mixed>> */
    private function recentTransactions(User $user): array
    {
        $titles = fn (string $model): Builder => $this->finance->visible($model::query(), $user)->select('id');

        return DB::table('financial_transactions')
            ->where('tenant_id', app(TenantContext::class)->idOrFail())
            ->where(fn ($q) => $q->whereIn('payable_id', $titles(AccountPayable::class))->orWhereIn('receivable_id', $titles(AccountReceivable::class)))
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit(8)
            ->get(['uuid', 'kind', 'direction', 'amount', 'occurred_on', 'payable_id', 'receivable_id'])
            ->map(function ($t) {
                $title = $t->payable_id !== null ? AccountPayable::query()->find($t->payable_id) : AccountReceivable::query()->find($t->receivable_id);

                return ['kind' => $t->kind, 'direction' => $t->direction, 'amount' => number_format((float) $t->amount, 2, '.', ''), 'occurred_on' => (string) $t->occurred_on,
                    'description' => $title?->description];
            })->all();
    }
}
