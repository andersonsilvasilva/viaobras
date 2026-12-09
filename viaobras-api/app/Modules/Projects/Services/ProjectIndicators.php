<?php

namespace App\Modules\Projects\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\ConstructionDiary;
use App\Models\FinancialTransaction;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Modules\Supplies\Services\LocalDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores da obra (Fase 6C): RDOs criados e atividades atrasadas (término planejado já passou e menos de 100%,
 * D-P75). Cada um só é calculado para quem tem a permissão do módulo; sem ela o campo não vai na resposta.
 */
final class ProjectIndicators
{
    /** @param  Builder<Project>  $query  já com `projects.*` selecionado */
    public function add(Builder $query, User $user): Builder
    {
        if ($user->can('diary.view')) {
            $query->selectSub(ConstructionDiary::query()->selectRaw('count(*)')
                ->whereColumn('construction_diaries.project_id', 'projects.id'), 'diaries_count');
        }
        if ($user->can('schedules.view')) {
            $query->selectSub(ScheduleTask::query()->selectRaw('count(*)')
                ->join('schedules', fn ($join) => $join->on('schedules.id', '=', 'schedule_tasks.schedule_id')
                    ->on('schedules.tenant_id', '=', 'schedule_tasks.tenant_id'))
                ->whereColumn('schedules.project_id', 'projects.id')
                ->where('schedule_tasks.kind', '!=', 'summary')
                ->where('schedule_tasks.percent_complete', '<', 100)
                ->whereDate('schedule_tasks.planned_end', '<', LocalDay::today()), 'late_tasks');
        }

        if ($user->can('finance.view')) {
            $this->addFinance($query);
        }

        return $query;
    }

    /**
     * Custos da obra (contas a pagar não canceladas): total, pago, o que vence hoje e o que foi pago hoje. Exige
     * `finance.view`. Valor devido de um título = valor + juros + multa − desconto.
     *
     * @param  Builder<Project>  $query
     */
    private function addFinance(Builder $query): void
    {
        $owed = '(accounts_payable.amount + accounts_payable.interest + accounts_payable.penalty - accounts_payable.discount)';
        $titles = fn () => AccountPayable::query()->whereColumn('accounts_payable.project_id', 'projects.id')->where('accounts_payable.status', '!=', 'canceled');
        $today = LocalDay::today();

        $query->selectSub($titles()->selectRaw("coalesce(sum($owed), 0)"), 'cost_total')
            ->selectSub($titles()->selectRaw('coalesce(sum(accounts_payable.amount_paid), 0)'), 'cost_paid')
            ->selectSub($titles()->whereIn('accounts_payable.status', ['open', 'partial'])->whereDate('accounts_payable.due_date', $today)
                ->selectRaw("coalesce(sum($owed - accounts_payable.retention_total - accounts_payable.amount_paid), 0)"), 'due_today')
            ->selectSub(FinancialTransaction::query()->join('accounts_payable', fn ($join) => $join->on('accounts_payable.id', '=', 'financial_transactions.payable_id')
                ->on('accounts_payable.tenant_id', '=', 'financial_transactions.tenant_id'))
                ->whereColumn('accounts_payable.project_id', 'projects.id')->whereDate('financial_transactions.occurred_on', $today)
                ->selectRaw("coalesce(sum(case when financial_transactions.kind = 'payment' then financial_transactions.amount when financial_transactions.kind = 'reversal' then -financial_transactions.amount else 0 end), 0)"), 'paid_today');
    }

    /**
     * Números do topo da lista de obras, das obras que a pessoa vê: despesas e receitas em aberto e do dia, saúde
     * financeira (custo ÷ contrato, só obras com contrato) e pedidos de compra em aberto. Cada bloco exige a
     * permissão do módulo; sem ela vem nulo.
     *
     * @return array<string, mixed>
     */
    public function totals(User $user, Builder $visible): array
    {
        $ids = (clone $visible)->reorder()->select('projects.id');
        $today = LocalDay::today();
        $out = ['expenses_open' => null, 'expenses_due_today' => null, 'revenues_open' => null, 'revenues_due_today' => null, 'health' => null, 'orders_open' => null];

        if ($user->can('finance.view')) {
            foreach (['expenses' => AccountPayable::class, 'revenues' => AccountReceivable::class] as $key => $model) {
                $table = (new $model)->getTable();
                $balance = "($table.amount + $table.interest + $table.penalty - $table.discount - $table.retention_total - $table.amount_paid)";
                $open = fn () => $model::query()->whereIn("$table.project_id", $ids)->whereIn("$table.status", ['open', 'partial']);
                $out["{$key}_open"] = $this->money($open()->sum(DB::raw($balance)));
                $out["{$key}_due_today"] = $this->money($open()->whereDate("$table.due_date", $today)->sum(DB::raw($balance)));
            }
            $contracts = Project::query()->whereIn('projects.id', $ids)->where('contract_value', '>', 0);
            $contract = (string) (clone $contracts)->sum('contract_value');
            if (bccomp($contract, '0', 2) === 1) {
                $cost = AccountPayable::query()->whereIn('project_id', (clone $contracts)->select('projects.id'))->where('status', '!=', 'canceled')
                    ->sum(DB::raw('(amount + interest + penalty - discount)'));
                $out['health'] = ['cost' => $this->money($cost), 'contract' => $this->money($contract), 'percent' => (int) round((float) $cost / (float) $contract * 100)];
            }
        }
        if ($user->can('supplies.view')) {
            $out['orders_open'] = PurchaseOrder::query()->whereIn('project_id', $ids)->whereIn('status', ['pending', 'approved', 'issued', 'partially_received'])->count();
        }

        return $out;
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public function load(Project $project, User $user): void
    {
        $row = $this->add(Project::query()->select('projects.*')->whereKey($project->id), $user)->firstOrFail();
        foreach (['diaries_count', 'late_tasks', 'cost_total', 'cost_paid', 'due_today', 'paid_today'] as $indicator) {
            if ($row->getAttribute($indicator) !== null) {
                $project->setAttribute($indicator, $row->getAttribute($indicator));
            }
        }
    }
}
