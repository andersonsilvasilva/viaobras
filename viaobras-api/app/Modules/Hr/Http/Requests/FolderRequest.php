<?php

namespace App\Modules\Hr\Http\Requests;

use App\Models\HrFolder;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/** Pasta de documentos do RH: nome único na organização. */
class FolderRequest extends TenantRequest
{
    public function rules(): array
    {
        $current = $this->route('uuid') === null ? null : HrFolder::query()->where('uuid', $this->route('uuid'))->value('id');

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('hr_folders', 'name')->where('tenant_id', $this->tenantId())->ignore($current)],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nome'];
    }
}
