<?php

namespace App\Modules\Hr\Services;

use App\Models\DiaryLabor;
use App\Models\DocumentLink;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectAccess;

/**
 * Quem esteve nas obras num dia. Presente = lançado em algum diário de obra da data, mesmo em rascunho
 * (diferente do relatório de valores, que só conta diários enviados).
 */
final class DailyControl
{
    public function __construct(private readonly ProjectAccess $projects) {}

    /** @return list<array<string, mixed>> */
    public function day(User $user, string $date): array
    {
        $projects = $this->projects->visible(Project::query(), $user)->get(['id', 'name'])->keyBy('id');

        $present = DiaryLabor::query()
            ->join('construction_diaries', fn ($join) => $join->on('construction_diaries.id', '=', 'diary_labor.diary_id')
                ->on('construction_diaries.tenant_id', '=', 'diary_labor.tenant_id'))
            ->whereNotNull('diary_labor.employee_id')
            ->whereIn('construction_diaries.project_id', $projects->keys())
            ->whereDate('construction_diaries.diary_date', $date)
            ->get(['diary_labor.employee_id', 'construction_diaries.project_id'])
            ->groupBy('employee_id');

        // quem estava na empresa na data, mais quem aparece num diário dela
        $employees = Employee::query()->where(function ($q) use ($date, $present) {
            $q->where(fn ($a) => $a->where(fn ($h) => $h->whereNull('hired_at')->orWhereDate('hired_at', '<=', $date))
                ->where(fn ($t) => $t->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $date)))
                ->orWhereIn('id', $present->keys());
        })->orderBy('name')->get();

        $notes = EmployeeAttendance::query()->whereDate('date', $date)->get()->keyBy('employee_id');
        $files = DocumentLink::query()->where('linkable_type', 'employee_attendance')->whereIn('linkable_id', $notes->pluck('id'))
            ->selectRaw('linkable_id, count(*) as total')->groupBy('linkable_id')->pluck('total', 'linkable_id');

        return $employees->map(function (Employee $e) use ($present, $projects, $notes, $files) {
            $note = $notes->get($e->id);

            return [
                'uuid' => $e->uuid,
                'name' => $e->name,
                'labor_type' => $e->labor_type,
                'projects' => $present->get($e->id, collect())->pluck('project_id')->unique()->map(fn ($id) => $projects[$id]->name)->values()->all(),
                'id' => $note?->id,
                'absence_reason_id' => $note?->absence_reason_id,
                'note' => $note?->note,
                'files_count' => (int) ($files[$note?->id] ?? 0),
            ];
        })->all();
    }
}
