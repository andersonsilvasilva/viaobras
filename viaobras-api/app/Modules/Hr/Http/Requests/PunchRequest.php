<?php

namespace App\Modules\Hr\Http\Requests;

use App\Models\Employee;
use App\Modules\Teams\Http\Requests\TenantRequest;

/** Um dia da folha de ponto: gravado por funcionário + data; só os campos enviados mudam. */
class PunchRequest extends TenantRequest
{
    protected array $uuidRefs = ['employee_uuid' => [Employee::class, 'employee_id']];

    public function rules(): array
    {
        $time = ['nullable', 'date_format:H:i'];

        return [
            'employee_uuid' => ['required', 'uuid', $this->existsInTenant('employees')],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_1' => $time, 'end_1' => $time, 'start_2' => $time, 'end_2' => $time,
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['start_1' => 'início do 1º turno', 'end_1' => 'fim do 1º turno', 'start_2' => 'início do 2º turno', 'end_2' => 'fim do 2º turno', 'note' => 'observação'];
    }
}
