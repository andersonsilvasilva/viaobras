<?php

namespace App\Modules\Hr\Http\Requests;

use App\Models\Employee;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** Anotação do dia: gravada por funcionário + data; só os campos enviados mudam. */
class AttendanceRequest extends TenantRequest
{
    protected array $uuidRefs = ['employee_uuid' => [Employee::class, 'employee_id']];

    public function rules(): array
    {
        return [
            'employee_uuid' => ['required', 'uuid', $this->existsInTenant('employees')],
            'date' => ['required', 'date_format:Y-m-d'],
            'absence_reason_id' => ['nullable', 'integer', Rule::exists('absence_reasons', 'id')->where('tenant_id', $this->tenantId())],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['employee_uuid' => 'funcionário', 'date' => 'data', 'absence_reason_id' => 'justificativa', 'note' => 'observação'];
    }
}
