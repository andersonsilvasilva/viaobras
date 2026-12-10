<?php

namespace App\Modules\Diary\Services;

use App\Models\ConstructionDiary;
use App\Models\DiaryAbsence;
use App\Models\DiaryLabor;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\Project;
use App\Models\User;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Ausências do RDO. A justificativa é uma só: a do funcionário no dia, no controle diário do RH. A observação
 * escrita no RDO só é levada ao RH quando lá não há uma, e a do RH nunca é trazida para o RDO.
 */
final class DiaryAbsences
{
    public function __construct(private readonly RegistryService $registry) {}

    /** Funcionários da empresa da obra na data. */
    public function eligible(int $projectId, string $date): Builder
    {
        return Employee::query()
            ->where('company_id', Project::query()->whereKey($projectId)->value('company_id'))
            ->where(fn ($q) => $q->whereNull('hired_at')->orWhereDate('hired_at', '<=', $date))
            ->where(fn ($q) => $q->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $date));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function rows(ConstructionDiary $diary, array $rows, User $actor): array
    {
        $date = $diary->diary_date->toDateString();
        $seen = [];
        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row['employee_id'];
            if (isset($seen[$id])) {
                throw new DomainRuleException('A ausência do funcionário foi lançada duas vezes.');
            }
            $seen[$id] = true;
            $employee = $this->eligible($diary->project_id, $date)->whereKey($id)->first()
                ?? throw new DomainRuleException('O funcionário não é da empresa da obra nesta data.');
            $note = trim((string) ($row['note'] ?? '')) ?: null;
            $this->record($employee, $date, $row, $note, $actor);

            $out[] = ['employee_id' => $id, 'description' => $employee->name, 'note' => $note];
        }

        return $out;
    }

    /** Quem está em Mão de obra não pode estar também em Ausências do mesmo RDO. */
    public function assertNotWorking(ConstructionDiary $diary): void
    {
        $both = DiaryAbsence::query()->where('diary_id', $diary->id)
            ->whereIn('employee_id', DiaryLabor::query()->select('employee_id')->where('diary_id', $diary->id)->whereNotNull('employee_id'))
            ->value('description');

        if ($both !== null) {
            throw new DomainRuleException("{$both} está em Mão de obra e em Ausências.");
        }
    }

    /** Justificativa atual de cada funcionário na data: employee_id => [id, name]. */
    public function reasons(string $date, Collection $employeeIds): Collection
    {
        return EmployeeAttendance::query()->join('absence_reasons', fn ($join) => $join
            ->on('absence_reasons.id', '=', 'employee_attendances.absence_reason_id')
            ->on('absence_reasons.tenant_id', '=', 'employee_attendances.tenant_id'))
            ->whereDate('employee_attendances.date', $date)->whereIn('employee_attendances.employee_id', $employeeIds)
            ->get(['employee_attendances.employee_id', 'absence_reasons.id as reason_id', 'absence_reasons.name'])
            ->mapWithKeys(fn ($r) => [$r->employee_id => ['id' => (int) $r->reason_id, 'name' => $r->name]]);
    }

    /** Congela no RDO a justificativa vigente (chamado no envio para aprovação). */
    public function freeze(ConstructionDiary $diary): void
    {
        $absences = DiaryAbsence::query()->where('diary_id', $diary->id)->get();
        $reasons = $this->reasons($diary->diary_date->toDateString(), $absences->pluck('employee_id'));

        foreach ($absences as $absence) {
            $absence->forceFill(['reason_name' => $reasons[$absence->employee_id]['name'] ?? null])->save();
        }
    }

    /** @param  array<string, mixed>  $row */
    private function record(Employee $employee, string $date, array $row, ?string $note, User $actor): void
    {
        $current = EmployeeAttendance::query()->where('employee_id', $employee->id)->whereDate('date', $date)->first();
        $data = [];
        if (array_key_exists('absence_reason_id', $row)) {
            $data['absence_reason_id'] = $row['absence_reason_id'];
        }
        if ($note !== null && ($current?->note ?? '') === '') {
            $data['note'] = $note;
        }

        if ($current !== null) {
            if ($data !== []) {
                $this->registry->update($current, $data, $actor);
            }
        } elseif (array_filter($data) !== []) {
            $this->registry->create(new EmployeeAttendance, ['employee_id' => $employee->id, 'date' => $date] + $data, $actor);
        }
    }
}
