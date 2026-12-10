<?php

namespace App\Modules\Hr\Services;

use App\Models\DiaryLabor;
use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Projects\Services\ProjectAccess;

/**
 * Relatório de efetivos a partir do diário de obra (RDO enviado ou aprovado), só das obras que a pessoa vê.
 * Um dia em que o funcionário aparece vale uma diária (mesmo em duas obras); horas em branco contam como a jornada;
 * hora extra é o que passa da jornada no dia. Por obra, o valor do dia é repartido na proporção das horas.
 */
final class Timesheet
{
    public const STANDARD_HOURS = '8';

    public const STATUSES = ['submitted', 'approved'];

    public function __construct(private readonly ProjectAccess $projects) {}

    /** @return array<string, mixed> */
    public function report(User $user, string $from, string $to, ?string $projectUuid): array
    {
        $visible = $this->projects->visible(Project::query(), $user);
        if ($projectUuid !== null) {
            $visible->where('projects.uuid', $projectUuid);
        }
        $projects = $visible->get(['id', 'uuid', 'code', 'name'])->keyBy('id');

        $entries = DiaryLabor::query()
            ->join('construction_diaries', fn ($join) => $join->on('construction_diaries.id', '=', 'diary_labor.diary_id')
                ->on('construction_diaries.tenant_id', '=', 'diary_labor.tenant_id'))
            ->whereNotNull('diary_labor.employee_id')
            ->whereIn('construction_diaries.project_id', $projects->keys())
            ->whereIn('construction_diaries.status', self::STATUSES)
            ->whereDate('construction_diaries.diary_date', '>=', $from)
            ->whereDate('construction_diaries.diary_date', '<=', $to)
            ->orderBy('construction_diaries.diary_date')
            ->get(['diary_labor.employee_id', 'diary_labor.hours', 'construction_diaries.project_id', 'construction_diaries.diary_date']);

        $days = [];
        foreach ($entries as $entry) {
            $date = substr((string) $entry->diary_date, 0, 10);
            $hours = (string) ($entry->hours ?? self::STANDARD_HOURS);
            $days[$entry->employee_id][$date][$entry->project_id] = Dec::add($days[$entry->employee_id][$date][$entry->project_id] ?? '0', $hours);
        }

        $employees = Employee::query()->withTrashed()->with('jobTitle:id,name')->whereIn('id', array_keys($days))->orderBy('name')->get();
        $rows = [];
        $daily = [];
        $byProject = [];
        $sum = ['days' => 0, 'hours' => '0', 'base' => '0', 'overtime' => '0', 'total' => '0'];

        foreach ($employees as $employee) {
            $dailyRate = (string) ($employee->daily_rate ?? '0');
            $overtimeRate = (string) ($employee->overtime_rate ?? '0');
            $hours = $extraHours = $base = $extra = '0';

            foreach ($days[$employee->id] as $date => $perProject) {
                $dayHours = Dec::add('0', ...array_values($perProject));
                $dayExtraHours = Dec::cmp($dayHours, self::STANDARD_HOURS) === 1 ? Dec::sub($dayHours, self::STANDARD_HOURS) : '0';
                $dayExtra = Dec::round(bcmul($dayExtraHours, $overtimeRate, 6));
                $hours = Dec::add($hours, $dayHours);
                $extraHours = Dec::add($extraHours, $dayExtraHours);
                $base = Dec::add($base, $dailyRate);
                $extra = Dec::add($extra, $dayExtra);
                $dayTotal = Dec::add($dailyRate, $dayExtra);

                foreach ($perProject as $projectId => $projectHours) {
                    $project = $projects[$projectId];
                    $daily[] = ['date' => $date, 'employee_uuid' => $employee->uuid, 'employee' => $employee->name,
                        'project' => $project->name, 'project_uuid' => $project->uuid, 'job_title' => $employee->jobTitle?->name,
                        'hours' => Dec::round($projectHours)];
                    $share = Dec::round(bcdiv(bcmul($dayTotal, $projectHours, 8), $dayHours, 8));
                    $acc = $byProject[$projectId] ?? ['uuid' => $project->uuid, 'code' => $project->code, 'name' => $project->name,
                        'workers' => [], 'days' => 0, 'hours' => '0', 'total' => '0'];
                    $acc['workers'][$employee->id] = true;
                    $acc['days']++;
                    $acc['hours'] = Dec::add($acc['hours'], $projectHours);
                    $acc['total'] = Dec::add($acc['total'], $share);
                    $byProject[$projectId] = $acc;
                }
            }

            $total = Dec::add($base, $extra);
            $rows[] = [
                'uuid' => $employee->uuid, 'name' => $employee->name, 'job_title' => $employee->jobTitle?->name,
                'days' => count($days[$employee->id]), 'hours' => Dec::round($hours), 'overtime_hours' => Dec::round($extraHours),
                'daily_rate' => $employee->daily_rate === null ? null : Dec::round($dailyRate),
                'overtime_rate' => $employee->overtime_rate === null ? null : Dec::round($overtimeRate),
                'base' => Dec::round($base), 'overtime' => Dec::round($extra), 'total' => Dec::round($total),
            ];
            $sum['days'] += count($days[$employee->id]);
            foreach (['hours' => $hours, 'base' => $base, 'overtime' => $extra, 'total' => $total] as $key => $value) {
                $sum[$key] = Dec::add($sum[$key], $value);
            }
        }

        usort($daily, fn (array $a, array $b) => [$a['date'], $a['employee']] <=> [$b['date'], $b['employee']]);

        return [
            'from' => $from,
            'to' => $to,
            'standard_hours' => (int) self::STANDARD_HOURS,
            'employees' => $rows,
            'daily' => $daily,
            'projects' => collect($byProject)->sortBy('name')->map(fn (array $p) => [...$p, 'workers' => count($p['workers']),
                'hours' => Dec::round($p['hours']), 'total' => Dec::round($p['total'])])->values()->all(),
            'totals' => ['days' => $sum['days'], 'hours' => Dec::round($sum['hours']), 'base' => Dec::round($sum['base']),
                'overtime' => Dec::round($sum['overtime']), 'total' => Dec::round($sum['total'])],
        ];
    }
}
