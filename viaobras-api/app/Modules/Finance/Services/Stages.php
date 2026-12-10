<?php

namespace App\Modules\Finance\Services;

use App\Models\Budget;
use App\Models\BudgetGroup;
use App\Models\BudgetVersion;
use App\Models\Schedule;
use App\Models\ScheduleTask;
use Illuminate\Support\Collection;

/**
 * Etapas que um lançamento pode apontar. "Base": etapas da versão vigente de cada orçamento da obra. "Planejamento":
 * etapas e atividades do cronograma da obra.
 */
final class Stages
{
    /** @return list<array{value: string, name: string, depth: int}> */
    public function base(int $projectId): array
    {
        $versions = Budget::query()->where('project_id', $projectId)->whereNotNull('current_version_id')->pluck('current_version_id');

        return $this->tree('base', BudgetGroup::query()->whereIn('budget_version_id', $versions)->orderBy('sort_order')->orderBy('id')->get());
    }

    /** @return list<array{value: string, name: string, depth: int}> */
    public function planning(int $projectId): array
    {
        $schedules = Schedule::query()->where('project_id', $projectId)->pluck('id');

        return $this->tree('plan', ScheduleTask::query()->whereIn('schedule_id', $schedules)->orderBy('sort_order')->orderBy('id')->get());
    }

    /** A etapa (budget_group_id ou schedule_task_id) é desta obra? */
    public function belongs(string $column, int $id, int $projectId): bool
    {
        if ($column === 'schedule_task_id') {
            return ScheduleTask::query()->whereKey($id)
                ->whereIn('schedule_id', Schedule::query()->where('project_id', $projectId)->select('id'))->exists();
        }

        return BudgetGroup::query()->whereKey($id)->whereIn('budget_version_id', BudgetVersion::query()
            ->whereIn('budget_id', Budget::query()->where('project_id', $projectId)->select('id'))->select('id'))->exists();
    }

    /** @return list<array{value: string, name: string, depth: int}> */
    private function tree(string $prefix, Collection $nodes): array
    {
        $children = $nodes->groupBy(fn ($n) => $n->parent_id ?? 0);
        $walk = function (int $parent, int $depth) use (&$walk, $children, $prefix): array {
            return $children->get($parent, collect())->flatMap(fn ($n) => [
                ['value' => "{$prefix}:{$n->id}", 'name' => $n->name, 'depth' => $depth],
                ...$walk($n->id, $depth + 1),
            ])->all();
        };

        return $walk(0, 0);
    }
}
