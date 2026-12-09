<?php

namespace App\Modules\Budgets\Services;

use App\Models\BudgetVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Curva S planejada do orçamento, calculada sob demanda (sem tabela): o custo de cada item é distribuído por igual,
 * dia a dia, entre o início e o término planejados da atividade do cronograma ligada a ele. Itens sem atividade
 * datada ficam de fora e são informados em `unscheduled`. Sem cronograma gerado deste orçamento, `scheduled` é falso.
 */
final class SCurve
{
    /** @return array{scheduled: bool, total: string, unscheduled: string, points: list<array{date: string, value: string, percent: string}>} */
    public function for(BudgetVersion $version): array
    {
        $schedule = DB::table('schedules')->where('budget_version_id', $version->id)->orderBy('id')->first(['id']);
        $total = (string) DB::table('budget_items')->where('budget_version_id', $version->id)->sum('total_cost');
        if ($schedule === null) {
            return ['scheduled' => false, 'total' => $this->money($total), 'unscheduled' => $this->money($total), 'points' => []];
        }

        $tasks = DB::table('schedule_tasks')
            ->join('budget_items', fn ($join) => $join->on('budget_items.id', '=', 'schedule_tasks.budget_item_id')->on('budget_items.tenant_id', '=', 'schedule_tasks.tenant_id'))
            ->where('schedule_tasks.schedule_id', $schedule->id)->where('schedule_tasks.kind', '!=', 'summary')
            ->where('budget_items.budget_version_id', $version->id)
            ->get(['schedule_tasks.budget_item_id', 'schedule_tasks.planned_start', 'schedule_tasks.planned_end', 'budget_items.total_cost']);

        // um item pode estar em mais de uma atividade: o custo se divide pelas atividades
        $shares = $tasks->countBy('budget_item_id');
        $daily = [];
        $scheduled = '0';
        foreach ($tasks as $task) {
            $cost = bcdiv((string) $task->total_cost, (string) $shares[$task->budget_item_id], 6);
            $start = CarbonImmutable::parse($task->planned_start);
            $days = (int) $start->diffInDays(CarbonImmutable::parse($task->planned_end)) + 1;
            $perDay = bcdiv($cost, (string) $days, 8);
            for ($i = 0; $i < $days; $i++) {
                $key = $start->addDays($i)->toDateString();
                $daily[$key] = bcadd($daily[$key] ?? '0', $perDay, 8);
            }
            $scheduled = bcadd($scheduled, $cost, 6);
        }
        ksort($daily);

        $points = [];
        $running = '0';
        foreach ($daily as $date => $value) {
            $running = bcadd($running, $value, 8);
            $points[] = ['date' => $date, 'value' => $this->money($running),
                'percent' => bccomp($scheduled, '0', 2) === 1 ? number_format((float) bcmul(bcdiv($running, $scheduled, 8), '100', 4), 2, '.', '') : '0.00'];
        }

        return ['scheduled' => $points !== [], 'total' => $this->money($total), 'unscheduled' => $this->money(bcsub($total, $scheduled, 6)), 'points' => $points];
    }

    private function money(string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
