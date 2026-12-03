<?php

namespace App\Modules\Projects\Services;

use App\Models\ConstructionDiary;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Modules\Supplies\Services\LocalDay;
use Illuminate\Database\Eloquent\Builder;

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

        return $query;
    }

    public function load(Project $project, User $user): void
    {
        $row = $this->add(Project::query()->select('projects.*')->whereKey($project->id), $user)->firstOrFail();
        foreach (['diaries_count', 'late_tasks'] as $indicator) {
            if ($row->getAttribute($indicator) !== null) {
                $project->setAttribute($indicator, $row->getAttribute($indicator));
            }
        }
    }
}
