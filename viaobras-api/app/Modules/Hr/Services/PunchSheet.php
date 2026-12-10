<?php

namespace App\Modules\Hr\Services;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePunch;
use Illuminate\Support\Carbon;

/** Folha de ponto de um mês: todos os dias, com as horas trabalhadas e o que passou da jornada. */
final class PunchSheet
{
    /** @return array<string, mixed> */
    public function month(Employee $employee, string $month): array
    {
        $first = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();
        $saved = EmployeePunch::query()->where('employee_id', $employee->id)
            ->whereDate('date', '>=', $first->toDateString())->whereDate('date', '<=', $first->copy()->endOfMonth()->toDateString())
            ->get()->keyBy(fn (EmployeePunch $p) => $p->date->toDateString());

        $days = [];
        $totalWorked = $totalExtra = 0;
        for ($day = $first->copy(); $day->month === $first->month; $day->addDay()) {
            $p = $saved->get($day->toDateString());
            $times = array_map(fn (string $f) => $p?->{$f} === null ? null : substr((string) $p->{$f}, 0, 5), ['start_1' => 'start_1', 'end_1' => 'end_1', 'start_2' => 'start_2', 'end_2' => 'end_2']);
            $worked = $this->minutes($times['start_1'], $times['end_1']) + $this->minutes($times['start_2'], $times['end_2']);
            $extra = max(0, $worked - 60 * (int) Timesheet::STANDARD_HOURS);
            $totalWorked += $worked;
            $totalExtra += $extra;
            $days[] = ['date' => $day->toDateString(), ...$times, 'note' => $p?->note, 'worked_minutes' => $worked, 'overtime_minutes' => $extra];
        }

        $employee->loadMissing(['jobTitle', 'department', 'company.addresses']);
        $company = $employee->company;
        $address = $company?->addresses->firstWhere('kind', 'main') ?? $company?->addresses->first();

        return [
            'month' => $month,
            'employee' => [
                'uuid' => $employee->uuid, 'name' => $employee->name, 'document_number' => $employee->document_number,
                'registration_number' => $employee->registration_number, 'job_title' => $employee->jobTitle?->name,
                'department' => $employee->department?->name,
                'ctps' => EmployeeDocument::query()->where('employee_id', $employee->id)->where('name', 'CTPS (digital e física)')->value('description'),
            ],
            'company' => $company === null ? null : [
                'name' => $company->legal_name, 'document_number' => $company->document_number, 'phone' => $company->phone, 'email' => $company->email,
                'address' => $address === null ? null : implode(' - ', array_filter([trim("{$address->street}, {$address->number}", ', '), $address->district, "{$address->city}/{$address->state}"])),
            ],
            'days' => $days,
            'worked_minutes' => $totalWorked,
            'overtime_minutes' => $totalExtra,
        ];
    }

    private function minutes(?string $start, ?string $end): int
    {
        if ($start === null || $end === null) {
            return 0;
        }
        [$sh, $sm] = array_map('intval', explode(':', $start));
        [$eh, $em] = array_map('intval', explode(':', $end));

        return max(0, ($eh * 60 + $em) - ($sh * 60 + $sm));
    }
}
