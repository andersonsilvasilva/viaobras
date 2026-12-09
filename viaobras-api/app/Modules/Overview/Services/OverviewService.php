<?php

namespace App\Modules\Overview\Services;

use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\ConstructionDiary;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\Measurement;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Modules\Budgets\Services\BudgetAccess;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Contracts\Services\ContractAccess;
use App\Modules\Diary\Services\DiaryAccess;
use App\Modules\Finance\Services\FinanceSummary;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Supplies\Services\PurchaseRequestAccess;
use App\Modules\Supplies\Services\PurchasingAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/**
 * Números da Visão geral, só com o que o sistema já registra. Cada bloco usa a MESMA regra de visibilidade do módulo
 * (permissão e acesso por obra); sem a permissão, o bloco vem `null` e a tela não o mostra. Blocos novos entram aqui
 * à medida que os módulos forem implementados (o Financeiro entrou na 8A).
 */
final class OverviewService
{
    private const OPEN_PROJECTS = ['planning', 'in_progress', 'paused', 'delayed'];

    /** Obras em que se espera um RDO por dia. */
    private const RUNNING_PROJECTS = ['in_progress', 'delayed'];

    private const LISTED_PROJECTS = 8;

    public function __construct(
        private readonly ProjectAccess $projects,
        private readonly BudgetAccess $budgets,
        private readonly ContractAccess $contracts,
        private readonly PurchaseRequestAccess $purchases,
        private readonly PurchasingAccess $purchasing,
        private readonly DiaryAccess $diaries,
        private readonly FinanceSummary $finance,
        private readonly OverviewCharts $charts,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $today = LocalDay::today();

        return [
            'date' => $today,
            'projects' => $user->can('projects.view') || $user->can('projects.manage') ? $this->projects($user, $today) : null,
            'schedule' => $user->can('schedules.view') ? ['late_tasks' => $this->lateTasks($user, $today)->count()] : null,
            'budgets' => $user->can('budgets.view') ? $this->budgets($user) : null,
            'contracts' => $user->can('contracts.view') ? $this->contracts($user) : null,
            'measurements' => $user->can('measurements.view') ? $this->measurements($user) : null,
            'supplies' => $user->can('supplies.view') ? $this->supplies($user) : null,
            'diaries' => $user->can('diary.view') ? $this->diaries($user, $today) : null,
            'finance' => $user->can('finance.view') ? Arr::only($this->finance->for($user), ['payables', 'receivables', 'balance', 'cash_flow']) : null,
            'employees' => $user->can('employees.view') ? ['active' => Employee::query()->where('status', 'active')->count()] : null,
            'charts' => $this->charts->for($user, $today),
        ];
    }

    /** @return Builder<Project> */
    private function visibleProjects(User $user): Builder
    {
        return $this->projects->visible(Project::query(), $user);
    }

    /** @return array<string, mixed> */
    private function projects(User $user, string $today): array
    {
        $byStatus = $this->visibleProjects($user)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        // atrasada = marcada "Em atraso" ou com a previsão de término vencida
        $late = fn (Builder $query) => $query->whereIn('status', self::OPEN_PROJECTS)
            ->where(fn (Builder $q) => $q->where('status', 'delayed')->orWhereDate('expected_end_date', '<', $today));

        $open = $this->visibleProjects($user)->whereIn('status', self::OPEN_PROJECTS)
            ->orderByRaw('(status = ? or (expected_end_date is not null and expected_end_date < ?)) desc', ['delayed', $today])
            ->orderBy('code')->limit(self::LISTED_PROJECTS)->get();
        $lateTasks = $user->can('schedules.view')
            ? $this->lateTasks($user, $today)->selectRaw('schedules.project_id, count(*) as total')->groupBy('schedules.project_id')->pluck('total', 'project_id')
            : null;

        return [
            'total' => (int) $byStatus->sum(),
            'in_progress' => (int) $byStatus->only(self::RUNNING_PROJECTS)->sum(),
            'completed' => (int) $byStatus->get('completed', 0),
            'late' => $late($this->visibleProjects($user))->count(),
            'by_status' => collect(Project::STATUSES)->filter(fn (string $status) => $byStatus->has($status))
                ->map(fn (string $status) => ['status' => $status, 'total' => (int) $byStatus[$status]])->values()->all(),
            'open' => $open->map(fn (Project $project) => [
                'uuid' => $project->uuid,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status,
                'progress' => $project->progress,
                'expected_end_date' => $project->expected_end_date?->toDateString(),
                'late' => $project->status === 'delayed' || ($project->expected_end_date !== null && $project->expected_end_date->toDateString() < $today),
                'late_tasks' => $lateTasks === null ? null : (int) $lateTasks->get($project->id, 0),
            ])->all(),
        ];
    }

    /**
     * Atividades do cronograma com o término planejado vencido e menos de 100% (D-P75), em obras abertas.
     *
     * @return Builder<ScheduleTask>
     */
    private function lateTasks(User $user, string $today): Builder
    {
        return ScheduleTask::query()
            ->join('schedules', fn ($join) => $join->on('schedules.id', '=', 'schedule_tasks.schedule_id')
                ->on('schedules.tenant_id', '=', 'schedule_tasks.tenant_id'))
            ->whereIn('schedules.project_id', $this->visibleProjects($user)->whereIn('status', self::OPEN_PROJECTS)->select('projects.id'))
            ->where('schedule_tasks.kind', '!=', 'summary')
            ->where('schedule_tasks.percent_complete', '<', 100)
            ->whereDate('schedule_tasks.planned_end', '<', $today);
    }

    /**
     * Valor orçado = preço final da versão aprovada vigente de cada orçamento (as anteriores ficam "superseded").
     *
     * @return array<string, mixed>
     */
    private function budgets(User $user): array
    {
        $visible = fn () => $this->budgets->visible(Budget::query(), $user)->where('budgets.status', '!=', 'archived');
        $approved = BudgetVersion::query()->where('status', 'approved')->whereIn('budget_id', $visible()->select('budgets.id'))->get(['id', 'totals_snapshot']);

        return [
            'total' => $visible()->count(),
            'in_review' => $visible()->where('budgets.status', 'in_review')->count(),
            'approved' => $approved->count(),
            'approved_value' => $approved->reduce(fn (string $sum, BudgetVersion $v) => Dec::round(Dec::add($sum, (string) ($v->totals_snapshot['final_price'] ?? '0'))), '0.00'),
        ];
    }

    /** @return array<string, mixed> */
    private function contracts(User $user): array
    {
        $rows = $this->contracts->visible(Contract::query(), $user)->where('contracts.status', 'active')
            ->selectRaw('kind, count(*) as total, sum(current_value) as value')->groupBy('kind')->get()->keyBy('kind');
        $kind = fn (string $name) => [
            'active' => (int) ($rows->get($name)?->getAttribute('total') ?? 0),
            'value' => Dec::round((string) ($rows->get($name)?->getAttribute('value') ?? '0')),
        ];

        return ['customer' => $kind('customer'), 'supplier' => $kind('supplier')];
    }

    /**
     * Medições dos contratos visíveis. `awaiting_my_approval` exclui as que a própria pessoa enviou (D-P56);
     * `to_bill` (só para quem lança no Financeiro) são as aprovadas, com valor, ainda sem título válido.
     *
     * @return array<string, int|null>
     */
    private function measurements(User $user): array
    {
        $visible = fn () => Measurement::query()->whereIn('contract_id', $this->contracts->visible(Contract::query(), $user)->select('contracts.id'));

        return [
            'submitted' => $visible()->where('status', 'submitted')->count(),
            'awaiting_my_approval' => $user->can('measurements.approve')
                ? $visible()->where('status', 'submitted')->where('submitted_by', '!=', $user->getKey())->count() : 0,
            'to_bill' => $user->can('finance.manage') ? $visible()->where('status', 'approved')->where('net_value', '>', 0)
                ->whereDoesntHave('receivable', fn (Builder $q) => $q->where('status', '!=', 'canceled'))
                ->whereDoesntHave('payable', fn (Builder $q) => $q->where('status', '!=', 'canceled'))->count() : null,
        ];
    }

    /** @return array<string, int> */
    private function supplies(User $user): array
    {
        $visible = fn () => $this->purchases->visible(PurchaseRequest::query(), $user);

        return [
            'pending' => $visible()->where('status', 'pending')->count(),
            'late' => $visible()->late()->count(),
            'urgent' => $visible()->whereIn('status', PurchaseRequest::OPEN_STATUSES)->where('priority', 'urgent')->count(),
            'awaiting_my_approval' => $this->purchases->awaitingApproval($user),
            'orders_awaiting_my_approval' => $this->purchasing->awaitingApproval($user),
        ];
    }

    /** @return array<string, int> */
    private function diaries(User $user, string $today): array
    {
        $visible = fn () => $this->diaries->visible(ConstructionDiary::query(), $user);

        return [
            'drafts' => $visible()->where('status', 'draft')->count(),
            'submitted' => $visible()->where('status', 'submitted')->count(),
            'awaiting_my_approval' => $this->diaries->awaitingApproval($user),
            'projects_without_today' => $this->visibleProjects($user)->whereIn('status', self::RUNNING_PROJECTS)
                ->whereNotIn('projects.id', ConstructionDiary::query()->select('project_id')->whereDate('diary_date', $today))->count(),
        ];
    }
}
