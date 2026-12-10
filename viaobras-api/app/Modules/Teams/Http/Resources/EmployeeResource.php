<?php

namespace App\Modules\Teams\Http\Resources;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Funcionário. CPF completo só para quem tem `employees.manage`; os demais recebem a máscara (D-P21).
 *
 * @mixin Employee
 */
class EmployeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $full = (bool) $request->user()?->can('employees.manage');

        return [
            'uuid' => $this->uuid,
            'name' => $this->name,
            'registration_number' => $this->registration_number,
            'document_number' => $full ? $this->document_number : $this->maskedDocument(),
            'phone' => $this->phone,
            'email' => $this->email,
            'labor_type' => $this->labor_type,
            'contract_type' => $this->contract_type,
            'hired_at' => $this->hired_at?->toDateString(),
            'terminated_at' => $this->terminated_at?->toDateString(),
            'status' => $this->status,
            'admission_status' => $this->admission_status ?? 'pending',
            'documentation_status' => $this->documentation_status ?? 'pending',
            // complementares: só para quem administra funcionários (D-P21)
            $this->mergeWhen($full, fn () => [
                'rg' => $this->rg, 'birth_date' => $this->birth_date?->toDateString(), 'gender' => $this->gender,
                'rating' => $this->rating, 'receives_advance' => (bool) $this->receives_advance,
            ]),
            $this->mergeWhen((bool) $request->user()?->can('hr.view'), fn () => [
                'base_salary' => $this->base_salary, 'additional_cost' => $this->additional_cost,
                'daily_rate' => $this->daily_rate, 'overtime_rate' => $this->overtime_rate,
                'bank_name' => $this->bank_name, 'bank_agency' => $this->bank_agency, 'bank_account' => $this->bank_account,
                'pix_type' => $this->pix_type, 'pix_key' => $this->pix_key,
            ]),
            'company' => $this->whenLoaded('company', fn () => ['uuid' => $this->company->uuid, 'legal_name' => $this->company->legal_name]),
            'job_title' => $this->whenLoaded('jobTitle', fn () => $this->jobTitle?->only(['id', 'name'])),
            'department' => $this->whenLoaded('department', fn () => $this->department?->only(['id', 'name'])),
            'supervisor' => $this->whenLoaded('supervisor', fn () => $this->supervisor?->only(['uuid', 'name'])),
            'user' => $this->whenLoaded('user', fn () => $this->user?->only(['uuid', 'name'])),
            'certifications' => CertificationResource::collection($this->whenLoaded('certifications')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
