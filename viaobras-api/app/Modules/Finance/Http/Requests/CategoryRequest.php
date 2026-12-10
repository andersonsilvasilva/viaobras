<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\FinancialCategory;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Closure;
use Illuminate\Validation\Rule;

/** POST /finance/categories e PUT /finance/categories/{uuid}. O tipo é fixado na criação. */
class CategoryRequest extends TenantRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $current = $creating ? null : FinancialCategory::query()->where('uuid', $this->route('uuid'))->firstOrFail();
        $parent = $creating ? FinancialCategory::query()->where('uuid', (string) $this->input('parent_uuid'))->first() : null;
        // a subcategoria herda o tipo da categoria acima
        $kind = $current?->kind ?? $parent?->kind ?? $this->input('kind');

        return [
            'kind' => [$creating ? 'required' : 'prohibited', Rule::in($parent ? [$parent->kind] : FinancialCategory::KINDS)],
            'parent_uuid' => [$creating ? 'nullable' : 'prohibited', 'uuid', function (string $attribute, mixed $value, Closure $fail) use ($parent) {
                if ($parent === null) {
                    $fail('A categoria principal não foi encontrada.');
                } elseif ($parent->level() >= FinancialCategory::MAX_LEVELS) {
                    $fail('As categorias vão até '.FinancialCategory::MAX_LEVELS.' níveis.');
                }
            }],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('financial_categories', 'name')->where('tenant_id', $this->tenantId())->where('kind', $kind)->ignore($current?->id)],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    public function payload(): array
    {
        $data = parent::payload();
        if (array_key_exists('parent_uuid', $data)) {
            $data['parent_id'] = $data['parent_uuid'] === null ? null : FinancialCategory::query()->where('uuid', $data['parent_uuid'])->value('id');
            unset($data['parent_uuid']);
        }

        return $data;
    }

    public function attributes(): array
    {
        return ['kind' => 'tipo', 'name' => 'nome', 'status' => 'situação'];
    }
}
