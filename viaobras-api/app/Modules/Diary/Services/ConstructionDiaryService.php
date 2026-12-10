<?php

namespace App\Modules\Diary\Services;

use App\Models\ConstructionDiary;
use App\Models\DiaryAbsence;
use App\Models\DiaryActivity;
use App\Models\DiaryEquipment;
use App\Models\DiaryLabor;
use App\Models\DiaryMaterial;
use App\Models\DiaryOccurrence;
use App\Models\DiaryVisit;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Resource;
use App\Models\Schedule;
use App\Models\ScheduleTask;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Planning\Services\WorkingCalendar;
use App\Modules\Projects\Services\WorkScheduleService;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Supplies\Services\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Escrita do RDO (Fase 6C). Quem pode fazer o quê é decidido por quem chama (permissão e acesso à obra); aqui ficam as
 * regras do dado:
 * - um RDO por obra e data, nunca no futuro, em obra aberta (D-P139); número por obra, nunca reaproveitado (D-P140);
 * - só o rascunho muda; obra e data são fixadas na criação; excluir só o rascunho nunca enviado;
 * - cada bloco enviado SUBSTITUI o bloco inteiro; bloco ausente não muda;
 * - horas produtivas nascem do horário da obra naquele dia (D-P76);
 * - mão de obra é da equipe da obra na data ou cargo com quantidade; nomes são copiados (D-P145).
 */
final class ConstructionDiaryService
{
    private const HEADER = [
        'weather_morning', 'weather_afternoon', 'weather_night',
        'workable_morning', 'workable_afternoon', 'workable_night', 'productive_hours', 'notes',
    ];

    public const MAX_PERIODS = 4;

    public function __construct(
        private readonly RegistryService $registry,
        private readonly WorkScheduleService $schedules,
        private readonly DiaryAbsences $absences,
    ) {}

    /** @param  array<string, mixed>  $data  cabeçalho e blocos (labor, absences, equipment, activities, materials, occurrences, visits) */
    public function create(Project $project, string $date, array $data, User $actor): ConstructionDiary
    {
        return DB::transaction(function () use ($project, $date, $data, $actor) {
            // trava a obra: numeração e "um por dia" sem corrida
            $project = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            self::assertProjectOpen($project);
            $this->assertDate($date);

            if (ConstructionDiary::query()->where('project_id', $project->id)->whereDate('diary_date', $date)->exists()) {
                throw new DomainRuleException('A obra já tem um RDO nesta data.');
            }

            $diary = new ConstructionDiary;
            $diary->forceFill([
                'project_id' => $project->id,
                'number' => (int) ConstructionDiary::withTrashed()->where('project_id', $project->id)->max('number') + 1,
                'diary_date' => $date,
                'author_id' => $actor->getKey(),
            ]);
            $header = $this->header($data);
            $header['productive_hours'] ??= $this->defaultHours($project, $date);
            $this->registry->create($diary, $header, $actor);
            $this->replaceBlocks($diary, $data, $actor);

            return $diary->refresh();
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $data */
    public function update(ConstructionDiary $diary, array $data, User $actor): ConstructionDiary
    {
        return DB::transaction(function () use ($diary, $data, $actor) {
            $diary = $this->lockDraft($diary);
            $this->registry->update($diary, $this->header($data), $actor);
            $this->replaceBlocks($diary, $data, $actor);

            return $diary->refresh();
        });
    }

    public function delete(ConstructionDiary $diary, User $actor): void
    {
        DB::transaction(function () use ($diary, $actor) {
            $diary = $this->lockDraft($diary);
            if ($diary->submitted_at !== null) {
                throw new DomainRuleException('RDO já enviado não pode ser excluído: ajuste o rascunho e envie de novo.');
            }
            $this->registry->delete($diary, $actor); // lógica: o número continua ocupado
        });
    }

    /**
     * Repete mão de obra e equipamentos do RDO anterior mais recente (D-P145), substituindo os dois blocos. Fica de
     * fora quem não está mais na equipe na data e o equipamento que saiu do cadastro.
     *
     * @return array{from_number: int, skipped: list<string>}
     */
    public function copyFromPrevious(ConstructionDiary $diary, User $actor): array
    {
        return DB::transaction(function () use ($diary, $actor) {
            $diary = $this->lockDraft($diary);
            $previous = ConstructionDiary::query()->where('project_id', $diary->project_id)
                ->whereDate('diary_date', '<', $diary->diary_date->toDateString())->orderByDesc('diary_date')->first()
                ?? throw new DomainRuleException('Não há RDO anterior nesta obra.');

            $skipped = [];
            $labor = [];
            foreach ($previous->labor()->get() as $row) {
                $present = $row->employee_id !== null
                    ? $this->inTeam($diary, $row->employee_id)
                    : JobTitle::query()->whereKey($row->job_title_id)->exists();
                if (! $present) {
                    $skipped[] = $row->description;

                    continue;
                }
                $labor[] = $row->only(['employee_id', 'job_title_id', 'headcount', 'hours']);
            }

            $equipment = [];
            foreach ($previous->equipment()->get() as $row) {
                if ($row->equipment_id !== null && $this->availableEquipment($diary, $row->equipment_id) === null) {
                    $skipped[] = $row->description;

                    continue;
                }
                $equipment[] = $row->only(['equipment_id', 'description', 'hours_used']);
            }

            $this->replaceBlocks($diary, ['labor' => $labor, 'equipment' => $equipment], $actor);

            return ['from_number' => $previous->number, 'skipped' => $skipped];
        });
    }

    /** Obra concluída ou cancelada não recebe RDO novo, envio nem aprovação (D-P139). */
    public static function assertProjectOpen(Project $project): void
    {
        if (in_array($project->status, ['completed', 'canceled'], true)) {
            throw new DomainRuleException('A obra está concluída ou cancelada: não recebe RDO.');
        }
    }

    /** @return list<array{start: string, end: string}> horário da obra no dia da semana; vazio em dia não útil */
    public function defaultHours(Project $project, string $date): array
    {
        $day = CarbonImmutable::parse($date);
        if (! WorkingCalendar::for($project)->isWorking($day)) {
            return [];
        }
        $row = $this->schedules->forProject($project)['days'][$day->dayOfWeek];

        $periods = [];
        foreach ([1, 2] as $n) {
            if ($row["start_{$n}"] !== null) {
                $periods[] = ['start' => $row["start_{$n}"], 'end' => $row["end_{$n}"]];
            }
        }

        return $periods;
    }

    private function assertDate(string $date): void
    {
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if (! $valid) {
            throw new DomainRuleException('Data inválida.');
        }
        if ($date > LocalDay::today()) {
            throw new DomainRuleException('O RDO não pode ter data futura.');
        }
    }

    private function lockDraft(ConstructionDiary $diary): ConstructionDiary
    {
        $locked = ConstructionDiary::query()->whereKey($diary->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isDraft()) {
            throw new DomainRuleException('Só é possível alterar ou excluir um RDO em rascunho.');
        }

        return $locked;
    }

    /** @param  array<string, mixed>  $data  @return array<string, mixed> */
    private function header(array $data): array
    {
        $header = array_intersect_key($data, array_flip(self::HEADER));
        foreach (['weather_morning', 'weather_afternoon', 'weather_night'] as $field) {
            if (isset($header[$field]) && ! in_array($header[$field], ConstructionDiary::WEATHER, true)) {
                throw new DomainRuleException('Condição climática inválida.');
            }
        }
        if (isset($header['productive_hours'])) {
            $header['productive_hours'] = $this->periods($header['productive_hours']);
        }

        return $header;
    }

    /** @param  array<int, array<string, mixed>>  $periods  @return list<array{start: string, end: string}> */
    private function periods(array $periods): array
    {
        if (count($periods) > self::MAX_PERIODS) {
            throw new DomainRuleException('Informe no máximo '.self::MAX_PERIODS.' períodos de horas produtivas.');
        }
        $out = [];
        $previousEnd = null;
        foreach (array_values($periods) as $period) {
            $start = $this->time($period['start'] ?? null);
            $end = $this->time($period['end'] ?? null);
            if ($start === null || $end === null || $end <= $start || ($previousEnd !== null && $start < $previousEnd)) {
                throw new DomainRuleException('Os períodos precisam estar em ordem, sem sobreposição, com o término depois do início.');
            }
            $out[] = ['start' => $start, 'end' => $end];
            $previousEnd = $end;
        }

        return $out;
    }

    private function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value) !== 1) {
            throw new DomainRuleException('Use o horário no formato HH:MM.');
        }

        return (string) $value;
    }

    /** @param  array<string, mixed>  $data */
    private function replaceBlocks(ConstructionDiary $diary, array $data, User $actor): void
    {
        $blocks = [
            'labor' => [DiaryLabor::class, fn (array $rows) => $this->labor($diary, $rows)],
            'absences' => [DiaryAbsence::class, fn (array $rows) => $this->absences->rows($diary, $rows, $actor)],
            'equipment' => [DiaryEquipment::class, fn (array $rows) => array_map(fn (array $r) => $this->equipmentRow($diary, $r), $rows)],
            'activities' => [DiaryActivity::class, fn (array $rows) => $this->activities($diary, $rows)],
            'materials' => [DiaryMaterial::class, fn (array $rows) => array_map(fn (array $r) => $this->material($diary, $r), $rows)],
            'occurrences' => [DiaryOccurrence::class, fn (array $rows) => array_map($this->occurrence(...), $rows)],
            'visits' => [DiaryVisit::class, fn (array $rows) => array_map($this->visit(...), $rows)],
        ];

        foreach ($blocks as $key => [$model, $build]) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $rows = $build(array_values($data[$key]));
            foreach ($model::query()->where('diary_id', $diary->id)->get() as $old) {
                $this->registry->delete($old, $actor);
            }
            foreach ($rows as $row) {
                $this->registry->create(new $model, ['diary_id' => $diary->id] + $row, $actor);
            }
        }

        $this->absences->assertNotWorking($diary);
    }

    private function labor(ConstructionDiary $diary, array $rows): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $employeeId = $row['employee_id'] ?? null;
            $jobTitleId = $row['job_title_id'] ?? null;
            if (($employeeId === null) === ($jobTitleId === null)) {
                throw new DomainRuleException('Informe o funcionário ou o cargo.');
            }
            $hours = $this->hours($row['hours'] ?? null);

            if ($employeeId !== null) {
                if (! $this->inTeam($diary, (int) $employeeId)) {
                    throw new DomainRuleException('O funcionário não está na equipe da obra nesta data.');
                }
                if (isset($seen[(int) $employeeId])) {
                    throw new DomainRuleException('O funcionário foi lançado duas vezes.');
                }
                $seen[(int) $employeeId] = true;
                $out[] = ['employee_id' => (int) $employeeId, 'job_title_id' => null, 'headcount' => 1, 'hours' => $hours,
                    'description' => Employee::query()->findOrFail($employeeId)->name];

                continue;
            }

            $jobTitle = JobTitle::query()->find($jobTitleId) ?? throw new DomainRuleException('Cargo não encontrado.');
            $headcount = (int) ($row['headcount'] ?? 0);
            if ($headcount < 1 || $headcount > 9999) {
                throw new DomainRuleException('Informe a quantidade de pessoas.');
            }
            $out[] = ['employee_id' => null, 'job_title_id' => $jobTitle->id, 'headcount' => $headcount, 'hours' => $hours,
                'description' => $jobTitle->name];
        }

        return $out;
    }

    private function inTeam(ConstructionDiary $diary, int $employeeId): bool
    {
        $date = $diary->diary_date->toDateString();

        return Employee::query()->whereKey($employeeId)->exists()
            && ProjectMember::query()->where('project_id', $diary->project_id)->where('employee_id', $employeeId)
                ->whereDate('started_on', '<=', $date)
                ->where(fn ($q) => $q->whereNull('ended_on')->orWhereDate('ended_on', '>=', $date))
                ->exists();
    }

    private function availableEquipment(ConstructionDiary $diary, int $equipmentId): ?Equipment
    {
        $companyId = Project::query()->whereKey($diary->project_id)->value('company_id');

        return Equipment::query()->whereKey($equipmentId)->where('company_id', $companyId)->where('status', '!=', 'retired')->first();
    }

    private function equipmentRow(ConstructionDiary $diary, array $row): array
    {
        $hours = $this->hours($row['hours_used'] ?? null);

        if (! empty($row['equipment_id'])) {
            $equipment = $this->availableEquipment($diary, (int) $row['equipment_id'])
                ?? throw new DomainRuleException('Escolha um equipamento ativo da empresa da obra.');

            return ['equipment_id' => $equipment->id, 'description' => $equipment->name, 'hours_used' => $hours];
        }

        return ['equipment_id' => null, 'description' => $this->required($row['description'] ?? null, 'Descreva o equipamento.'), 'hours_used' => $hours];
    }

    private function activities(ConstructionDiary $diary, array $rows): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $status = $row['status'] ?? 'executed';
            if (! in_array($status, ['executed', 'paralyzed'], true)) {
                throw new DomainRuleException('Situação da atividade inválida.');
            }
            $task = ScheduleTask::query()->whereKey($row['task_id'] ?? 0)
                ->whereIn('schedule_id', Schedule::query()->select('id')->where('project_id', $diary->project_id))
                ->first() ?? throw new DomainRuleException('Escolha uma atividade do planejamento desta obra.');
            if ($task->kind === 'summary') {
                throw new DomainRuleException('Etapas não recebem lançamento: escolha uma atividade.');
            }
            if (isset($seen["{$status}:{$task->id}"])) {
                throw new DomainRuleException("\"{$task->name}\" foi lançada duas vezes.");
            }
            $seen["{$status}:{$task->id}"] = true;

            $base = ['task_id' => $task->id, 'description' => Str::limit("{$task->wbs_code} {$task->name}", 300, ''),
                'status' => $status, 'mode' => null, 'quantity' => null, 'percent' => null, 'reason' => null];

            if ($status === 'paralyzed') {
                $out[] = ['reason' => $this->required($row['reason'] ?? null, 'Informe o motivo da paralisação.')] + $base;

                continue;
            }

            $mode = $row['mode'] ?? null;
            if ($mode === 'percent') {
                $percent = $this->decimal($row['percent'] ?? null, 2, 'Informe o percentual executado no dia.');
                if (bccomp($percent, '100', 2) === 1) {
                    throw new DomainRuleException('O percentual do dia não pode passar de 100%.');
                }
                $out[] = ['mode' => 'percent', 'percent' => $percent] + $base;
            } elseif ($mode === 'quantity') {
                if ($task->quantity === null || bccomp((string) $task->quantity, '0', 4) !== 1) {
                    throw new DomainRuleException("\"{$task->name}\" não tem quantidade prevista: lance por percentual.");
                }
                $out[] = ['mode' => 'quantity', 'quantity' => $this->decimal($row['quantity'] ?? null, 4, 'Informe a quantidade executada no dia.')] + $base;
            } else {
                throw new DomainRuleException('Escolha lançar por quantidade ou por percentual.');
            }
        }

        return $out;
    }

    private function material(ConstructionDiary $diary, array $row): array
    {
        $movement = $row['movement'] ?? null;
        if (! in_array($movement, ['received', 'used'], true)) {
            throw new DomainRuleException('Informe se o material foi recebido ou utilizado.');
        }
        $supplierId = $row['supplier_id'] ?? null;
        $itemId = $row['purchase_request_item_id'] ?? null;
        if ($movement === 'used' && ($supplierId !== null || $itemId !== null)) {
            throw new DomainRuleException('Fornecedor e solicitação valem só para material recebido.');
        }

        if (! empty($row['resource_id'])) {
            $resource = Resource::query()->with('unit:id,code')->find($row['resource_id']);
            if ($resource === null || $resource->kind !== 'material' || $resource->status !== 'active') {
                throw new DomainRuleException('Escolha um material ativo do catálogo.');
            }
            $material = ['resource_id' => $resource->id, 'description' => $resource->name, 'unit_code' => $resource->unit?->code ?? 'UN'];
        } else {
            $material = ['resource_id' => null,
                'description' => $this->required($row['description'] ?? null, 'Item digitado precisa de descrição e unidade.'),
                'unit_code' => $this->required($row['unit_code'] ?? null, 'Item digitado precisa de descrição e unidade.')];
        }

        if ($supplierId !== null && ! Supplier::query()->whereKey($supplierId)
            ->where('company_id', Project::query()->whereKey($diary->project_id)->value('company_id'))->exists()) {
            throw new DomainRuleException('Escolha um fornecedor da empresa da obra.');
        }

        // D-P147: só item de solicitação aprovada ou atendida da MESMA obra; é apenas a ligação
        if ($itemId !== null && ! PurchaseRequestItem::query()->whereKey($itemId)
            ->whereIn('request_id', PurchaseRequest::query()->select('id')->where('project_id', $diary->project_id)->whereIn('status', ['approved', 'quoting', 'ordered', 'received']))
            ->exists()) {
            throw new DomainRuleException('Escolha um item de solicitação aprovada ou atendida desta obra.');
        }

        return $material + [
            'movement' => $movement,
            'quantity' => $this->decimal($row['quantity'] ?? null, 4, 'A quantidade deve ser maior que zero.'),
            'supplier_id' => $supplierId,
            'purchase_request_item_id' => $itemId,
        ];
    }

    private function occurrence(array $row): array
    {
        $kind = $row['kind'] ?? 'occurrence';
        if (! in_array($kind, ['occurrence', 'comment'], true)) {
            throw new DomainRuleException('Tipo de ocorrência inválido.');
        }

        return ['kind' => $kind, 'description' => $this->required($row['description'] ?? null, 'Descreva a ocorrência ou o comentário.'),
            'impact' => ($row['impact'] ?? null) ?: null];
    }

    private function visit(array $row): array
    {
        $arrived = $this->time($row['arrived_at'] ?? null);
        $left = $this->time($row['left_at'] ?? null);
        if ($arrived !== null && $left !== null && $left < $arrived) {
            throw new DomainRuleException('A saída da visita não pode ser antes da chegada.');
        }

        return ['visitor_name' => $this->required($row['visitor_name'] ?? null, 'Informe o nome de quem visitou.'),
            'organization' => ($row['organization'] ?? null) ?: null, 'purpose' => ($row['purpose'] ?? null) ?: null,
            'arrived_at' => $arrived, 'left_at' => $left];
    }

    private function required(mixed $value, string $message): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new DomainRuleException($message);
        }

        return $value;
    }

    /** Número positivo com até $scale casas, como texto. */
    private function decimal(mixed $value, int $scale, string $message): string
    {
        $value = (string) $value;
        if (preg_match('/^\d{1,11}(\.\d{1,'.$scale.'})?$/', $value) !== 1 || bccomp($value, '0', $scale) !== 1) {
            throw new DomainRuleException($message);
        }

        return $value;
    }

    private function hours(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $hours = $this->decimal($value, 2, 'As horas devem ficar entre 0 e 24.');
        if (bccomp($hours, '24', 2) === 1) {
            throw new DomainRuleException('As horas devem ficar entre 0 e 24.');
        }

        return $hours;
    }
}
