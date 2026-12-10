<?php

namespace App\Modules\Hr\Http\Requests;

use App\Modules\Teams\Http\Requests\TenantRequest;

/** Item de uma pasta do RH. */
class FolderFileRequest extends TenantRequest
{
    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expires_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nome', 'description' => 'descrição', 'expires_at' => 'validade'];
    }
}
