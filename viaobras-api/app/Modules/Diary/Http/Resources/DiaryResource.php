<?php

namespace App\Modules\Diary\Http\Resources;

use App\Models\ConstructionDiary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * RDO. Quantidades e horas como TEXTO exato. `abilities` = o que quem consulta pode fazer agora. Blocos e histórico só
 * no detalhe. De funcionários e equipamentos aparece só o nome copiado no RDO (D-P146).
 *
 * @mixin ConstructionDiary
 */
class DiaryResource extends JsonResource
{
    /** @var array<string, mixed> */
    private array $extra = [];

    /** @param  array<string, mixed>  $extra  dados só do detalhe (abilities, cabeçalho da obra, vizinhos) */
    public function withDetail(array $extra): static
    {
        $this->extra = $extra;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'number' => $this->number,
            'date' => $this->diary_date->toDateString(),
            'status' => $this->status,
            'weather_morning' => $this->weather_morning,
            'weather_afternoon' => $this->weather_afternoon,
            'weather_night' => $this->weather_night,
            'workable_morning' => $this->workable_morning,
            'workable_afternoon' => $this->workable_afternoon,
            'workable_night' => $this->workable_night,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by_author' => $this->wasApprovedByAuthor(),
            'project' => $this->whenLoaded('project', fn () => $this->project?->only(['uuid', 'code', 'name'])),
            'author' => $this->whenLoaded('author', fn () => $this->author?->only(['uuid', 'name'])),
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->only(['uuid', 'name'])),
            'photos_count' => $this->when($this->photos_count !== null, fn () => (int) $this->photos_count),
            'notes' => $this->whenLoaded('labor', fn () => $this->notes),
            'productive_hours' => $this->whenLoaded('labor', fn () => $this->productive_hours),
            'labor' => $this->whenLoaded('labor', fn () => $this->labor->map(fn ($l) => [
                'employee_uuid' => $l->employee?->uuid, 'job_title_id' => $l->job_title_id, 'description' => $l->description,
                'headcount' => $l->headcount, 'hours' => $l->hours,
            ])->values()),
            'absences' => $this->whenLoaded('absences', fn () => $this->absences->map(fn ($a) => [
                'employee_uuid' => $a->employee?->uuid, 'description' => $a->description, 'absence_reason_id' => $a->absence_reason_id,
                'reason_name' => $a->reason_name, 'note' => $a->note,
            ])->values()),
            'equipment' => $this->whenLoaded('equipment', fn () => $this->equipment->map(fn ($e) => [
                'equipment_uuid' => $e->equipmentRecord?->uuid, 'description' => $e->description, 'hours_used' => $e->hours_used,
            ])->values()),
            'activities' => $this->whenLoaded('activities', fn () => $this->activities->map(fn ($a) => [
                'task_id' => $a->task_id, 'description' => $a->description, 'status' => $a->status, 'mode' => $a->mode,
                'quantity' => $a->quantity, 'percent' => $a->percent, 'applied_percent' => $a->applied_percent, 'reason' => $a->reason,
                'unit_code' => $a->task?->unit_code,
            ])->values()),
            'materials' => $this->whenLoaded('materials', fn () => $this->materials->map(fn ($m) => [
                'movement' => $m->movement, 'resource_uuid' => $m->resource?->uuid, 'description' => $m->description,
                'unit_code' => $m->unit_code, 'quantity' => $m->quantity,
                'supplier' => $m->supplier ? ['uuid' => $m->supplier->uuid, 'name' => $m->supplier->trade_name ?: $m->supplier->legal_name] : null,
                'purchase_request_item_id' => $m->purchase_request_item_id,
                'purchase_request_code' => $m->requestItem?->request?->code,
            ])->values()),
            'occurrences' => $this->whenLoaded('occurrences', fn () => $this->occurrences->map(fn ($o) => $o->only(['kind', 'description', 'impact']))->values()),
            'visits' => $this->whenLoaded('visits', fn () => $this->visits->map(fn ($v) => [
                'visitor_name' => $v->visitor_name, 'organization' => $v->organization, 'purpose' => $v->purpose,
                'arrived_at' => $v->arrived_at === null ? null : substr($v->arrived_at, 0, 5),
                'left_at' => $v->left_at === null ? null : substr($v->left_at, 0, 5),
            ])->values()),
            'history' => $this->whenLoaded('history', fn () => $this->history->map(fn ($h) => [
                'action' => $h->action, 'from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason,
                'at' => $h->changed_at?->toIso8601String(), 'by' => $h->changer?->only(['uuid', 'name']),
            ])->values()),
            $this->mergeWhen($this->extra !== [], fn () => $this->extra),
        ];
    }
}
