<?php

namespace App\Modules\Diary\Services;

use App\Models\AbsenceReason;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\PurchaseRequest;
use App\Models\Schedule;
use App\Models\ScheduleTask;
use App\Models\Supplier;
use App\Models\User;

/**
 * Listas para preencher o RDO de uma obra numa data. Quem lança o RDO recebe NOMES de equipe, cargos, equipamentos e
 * atividades mesmo sem acesso aos cadastros (D-P146); fornecedores e solicitações exigem a permissão de vê-los.
 */
final class DiaryFormOptions
{
    public function __construct(
        private readonly ConstructionDiaryService $diaries,
        private readonly DiaryAbsences $absences,
    ) {}

    /** @return array<string, mixed> */
    public function for(Project $project, string $date, User $user): array
    {
        $team = ProjectMember::query()->where('project_id', $project->id)->whereDate('started_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ended_on')->orWhereDate('ended_on', '>=', $date))->pluck('employee_id');
        $employees = $this->absences->eligible($project->id, $date)->orderBy('name')->get(['id', 'uuid', 'name']);
        $reasons = $this->absences->reasons($date, $employees->pluck('id'));

        return [
            'productive_hours' => $this->diaries->defaultHours($project, $date),
            'team' => Employee::query()->whereIn('id', $team)->orderBy('name')->get(['uuid', 'name']),
            'employees' => $employees->map(fn (Employee $e) => ['uuid' => $e->uuid, 'name' => $e->name])->values(),
            'absence_reasons' => AbsenceReason::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            // quem já tem justificativa no RH nesta data
            'attendances' => $employees->filter(fn (Employee $e) => $reasons->has($e->id))
                ->map(fn (Employee $e) => ['employee_uuid' => $e->uuid, 'absence_reason_id' => $reasons[$e->id]['id']])->values(),
            'job_titles' => JobTitle::query()->orderBy('name')->get(['id', 'name']),
            'equipment' => Equipment::query()->where('company_id', $project->company_id)->where('status', '!=', 'retired')
                ->orderBy('name')->get(['uuid', 'name']),
            'tasks' => ScheduleTask::query()->where('kind', '!=', 'summary')
                ->whereIn('schedule_id', Schedule::query()->select('id')->where('project_id', $project->id))
                ->orderBy('wbs_code')->get()
                ->map(fn (ScheduleTask $t) => ['id' => $t->id, 'wbs' => $t->wbs_code, 'name' => $t->name, 'unit_code' => $t->unit_code,
                    'quantity' => $t->quantity, 'percent_complete' => $t->percent_complete])
                ->sortBy('wbs', SORT_NATURAL)->values(),
            'suppliers' => $user->can('suppliers.view')
                ? Supplier::query()->where('company_id', $project->company_id)->where('status', 'active')->orderBy('legal_name')->get()
                    ->map(fn (Supplier $s) => ['uuid' => $s->uuid, 'name' => $s->trade_name ?: $s->legal_name])->values() : [],
            'request_items' => $user->can('supplies.view') ? $this->requestItems($project) : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function requestItems(Project $project): array
    {
        return PurchaseRequest::query()->with('items')->where('project_id', $project->id)
            ->whereIn('status', ['approved', 'quoting', 'ordered', 'received'])->orderByDesc('id')->get()
            ->flatMap(fn (PurchaseRequest $r) => $r->items->map(fn ($i) => [
                'id' => $i->id, 'code' => $r->code, 'description' => $i->description, 'unit_code' => $i->unit_code,
                'quantity' => $i->approved_quantity ?? $i->quantity,
            ]))->values()->all();
    }
}
