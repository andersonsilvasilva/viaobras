<?php

namespace App\Modules\Diary\Http\Requests;

use App\Models\ConstructionDiary;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Project;
use App\Models\Resource;
use App\Models\Supplier;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/**
 * POST /diaries e PUT /diaries/{uuid}. Obra e data só vão na criação. Cada bloco enviado é a lista INTEIRA do bloco
 * (bloco ausente não muda). Equipe, mesma obra, situação da solicitação e limites do avanço são regras do
 * ConstructionDiaryService.
 */
class DiaryRequest extends TenantRequest
{
    protected array $uuidRefs = ['project_uuid' => [Project::class, 'project_id']];

    /** bloco => [campo uuid, modelo, campo interno] */
    private const BLOCK_REFS = [
        'labor' => [['employee_uuid', Employee::class, 'employee_id']],
        'absences' => [['employee_uuid', Employee::class, 'employee_id']],
        'equipment' => [['equipment_uuid', Equipment::class, 'equipment_id']],
        'materials' => [['resource_uuid', Resource::class, 'resource_id'], ['supplier_uuid', Supplier::class, 'supplier_id']],
    ];

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $weather = ['sometimes', 'nullable', Rule::in(ConstructionDiary::WEATHER)];
        $hours = ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:24'];
        $time = ['nullable', 'date_format:H:i'];

        return [
            'project_uuid' => [$creating ? 'required' : 'prohibited', 'uuid', $this->existsInTenant('projects')],
            'date' => [$creating ? 'required' : 'prohibited', 'date_format:Y-m-d'],
            'weather_morning' => $weather, 'weather_afternoon' => $weather, 'weather_night' => $weather,
            'workable_morning' => ['sometimes', 'boolean'], 'workable_afternoon' => ['sometimes', 'boolean'], 'workable_night' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'productive_hours' => ['sometimes', 'array', 'max:4'],
            'productive_hours.*.start' => ['required', 'date_format:H:i'],
            'productive_hours.*.end' => ['required', 'date_format:H:i'],

            'labor' => ['sometimes', 'array', 'max:500'],
            'labor.*.employee_uuid' => ['nullable', 'uuid', $this->existsInTenant('employees')],
            'labor.*.job_title_id' => ['nullable', 'integer', $this->existsInTenant('job_titles', 'id', softDeletes: false)],
            'labor.*.headcount' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'labor.*.hours' => $hours,

            'absences' => ['sometimes', 'array', 'max:500'],
            'absences.*.employee_uuid' => ['required', 'uuid', $this->existsInTenant('employees')],
            'absences.*.absence_reason_id' => ['nullable', 'integer', Rule::exists('absence_reasons', 'id')->where('tenant_id', $this->tenantId())],
            'absences.*.note' => ['nullable', 'string', 'max:500'],

            'equipment' => ['sometimes', 'array', 'max:200'],
            'equipment.*.equipment_uuid' => ['nullable', 'uuid', $this->existsInTenant('equipment')],
            'equipment.*.description' => ['nullable', 'string', 'max:200'],
            'equipment.*.hours_used' => $hours,

            'activities' => ['sometimes', 'array', 'max:300'],
            'activities.*.task_id' => ['required', 'integer'],
            'activities.*.status' => ['required', Rule::in(['executed', 'paralyzed'])],
            'activities.*.mode' => ['nullable', Rule::in(['quantity', 'percent'])],
            'activities.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999999.9999', 'decimal:0,4'],
            'activities.*.percent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'activities.*.reason' => ['nullable', 'string', 'max:1000'],

            'materials' => ['sometimes', 'array', 'max:300'],
            'materials.*.movement' => ['required', Rule::in(['received', 'used'])],
            'materials.*.resource_uuid' => ['nullable', 'uuid', $this->existsInTenant('resources')],
            'materials.*.description' => ['required_without:materials.*.resource_uuid', 'nullable', 'string', 'max:500'],
            'materials.*.unit_code' => ['required_without:materials.*.resource_uuid', 'nullable', 'string', 'max:20'],
            'materials.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999.9999', 'decimal:0,4'],
            'materials.*.supplier_uuid' => ['nullable', 'uuid', $this->existsInTenant('suppliers')],
            'materials.*.purchase_request_item_id' => ['nullable', 'integer'],

            'occurrences' => ['sometimes', 'array', 'max:100'],
            'occurrences.*.kind' => ['required', Rule::in(['occurrence', 'comment'])],
            'occurrences.*.description' => ['required', 'string', 'max:2000'],
            'occurrences.*.impact' => ['nullable', 'string', 'max:500'],

            'visits' => ['sometimes', 'array', 'max:100'],
            'visits.*.visitor_name' => ['required', 'string', 'max:150'],
            'visits.*.organization' => ['nullable', 'string', 'max:150'],
            'visits.*.purpose' => ['nullable', 'string', 'max:300'],
            'visits.*.arrived_at' => $time,
            'visits.*.left_at' => $time,
        ];
    }

    /** Dados para o serviço, com os ids internos do tenant ativo. */
    public function payload(): array
    {
        $data = parent::payload();

        foreach (self::BLOCK_REFS as $block => $refs) {
            foreach ($refs as [$field, $model, $target]) {
                if (empty($data[$block])) {
                    continue;
                }
                $ids = $model::query()->whereIn('uuid', collect($data[$block])->pluck($field)->filter())->pluck('id', 'uuid');
                $data[$block] = array_map(function (array $row) use ($field, $target, $ids) {
                    $row[$target] = empty($row[$field]) ? null : $ids[$row[$field]];
                    unset($row[$field]);

                    return $row;
                }, array_values($data[$block]));
            }
        }

        return $data;
    }

    public function attributes(): array
    {
        return [
            'project_uuid' => 'obra', 'date' => 'data', 'notes' => 'observações', 'productive_hours' => 'horas produtivas',
            'productive_hours.*.start' => 'início', 'productive_hours.*.end' => 'término',
            'labor.*.employee_uuid' => 'funcionário', 'labor.*.job_title_id' => 'cargo', 'labor.*.headcount' => 'quantidade de pessoas', 'labor.*.hours' => 'horas',
            'absences.*.employee_uuid' => 'funcionário', 'absences.*.absence_reason_id' => 'justificativa', 'absences.*.note' => 'observação',
            'equipment.*.equipment_uuid' => 'equipamento', 'equipment.*.description' => 'descrição do equipamento', 'equipment.*.hours_used' => 'horas de uso',
            'activities.*.task_id' => 'atividade', 'activities.*.quantity' => 'quantidade executada', 'activities.*.percent' => 'percentual executado', 'activities.*.reason' => 'motivo',
            'materials.*.resource_uuid' => 'material', 'materials.*.description' => 'descrição', 'materials.*.unit_code' => 'unidade', 'materials.*.quantity' => 'quantidade', 'materials.*.supplier_uuid' => 'fornecedor',
            'occurrences.*.description' => 'descrição', 'occurrences.*.impact' => 'impacto',
            'visits.*.visitor_name' => 'nome de quem visitou', 'visits.*.organization' => 'empresa', 'visits.*.purpose' => 'motivo da visita',
            'visits.*.arrived_at' => 'chegada', 'visits.*.left_at' => 'saída',
        ];
    }
}
