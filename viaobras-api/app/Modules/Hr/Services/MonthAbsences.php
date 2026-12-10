<?php

namespace App\Modules\Hr\Services;

use App\Models\DiaryAbsence;
use App\Models\DiaryLabor;
use App\Models\EmployeeAttendance;
use Illuminate\Database\Query\JoinClause;

/**
 * Faltas de cada funcionário num período, para o pagamento. Falta é o dia com justificativa no controle diário ou com o
 * nome em Ausências de um RDO enviado ou aprovado; quem aparece em Mão de obra no dia não faltou. A justificativa
 * decide: abona (sim), não abona (não, ou sem justificativa) ou fica a avaliar.
 */
final class MonthAbsences
{
    /** @return array<int, array{unexcused: int, excused: int, pending: int}> por employee_id */
    public function count(string $from, string $to): array
    {
        $days = [];

        $diaries = fn ($query, string $table) => $query->join('construction_diaries', fn (JoinClause $join) => $join
            ->on('construction_diaries.id', '=', "{$table}.diary_id")->on('construction_diaries.tenant_id', '=', "{$table}.tenant_id"))
            ->whereNull('construction_diaries.deleted_at')
            ->whereIn('construction_diaries.status', Timesheet::STATUSES)
            ->whereDate('construction_diaries.diary_date', '>=', $from)
            ->whereDate('construction_diaries.diary_date', '<=', $to);

        foreach ($diaries(DiaryAbsence::query(), 'diary_absences')->get(['diary_absences.employee_id', 'construction_diaries.diary_date']) as $row) {
            $days[$row->employee_id][substr((string) $row->diary_date, 0, 10)] = 'unexcused';
        }

        $registered = EmployeeAttendance::query()
            ->join('absence_reasons', fn (JoinClause $join) => $join->on('absence_reasons.id', '=', 'employee_attendances.absence_reason_id')
                ->on('absence_reasons.tenant_id', '=', 'employee_attendances.tenant_id'))
            ->whereDate('employee_attendances.date', '>=', $from)->whereDate('employee_attendances.date', '<=', $to)
            ->get(['employee_attendances.employee_id', 'employee_attendances.date', 'absence_reasons.excuses_absence']);
        foreach ($registered as $row) {
            $days[$row->employee_id][$row->date->toDateString()] = match ($row->excuses_absence) {
                'yes' => 'excused', 'no' => 'unexcused', default => 'pending',
            };
        }

        foreach ($diaries(DiaryLabor::query(), 'diary_labor')->whereNotNull('diary_labor.employee_id')
            ->get(['diary_labor.employee_id', 'construction_diaries.diary_date']) as $row) {
            unset($days[$row->employee_id][substr((string) $row->diary_date, 0, 10)]);
        }

        return array_map(fn (array $dates) => array_replace(['unexcused' => 0, 'excused' => 0, 'pending' => 0], array_count_values($dates)), $days);
    }
}
