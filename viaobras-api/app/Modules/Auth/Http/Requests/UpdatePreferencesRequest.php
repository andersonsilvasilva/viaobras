<?php

namespace App\Modules\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'menu_order' => ['present', 'array', 'max:40'],
            'menu_order.*' => ['string', 'max:60', 'distinct'],
        ];
    }
}
