<?php

namespace App\Modules\Teams\Http\Requests;

/** Item da ficha de documentos: gravado pelo nome (cria ou atualiza). */
class ChecklistRequest extends TenantRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date'],
            'checked' => ['sometimes', 'boolean'],
            'removed' => ['sometimes', 'boolean'],
        ];
    }
}
