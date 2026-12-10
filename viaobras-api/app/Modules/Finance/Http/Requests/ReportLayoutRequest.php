<?php

namespace App\Modules\Finance\Http\Requests;

use App\Models\ReportLayout;
use App\Modules\Finance\Services\TaxRetention;
use App\Modules\Teams\Http\Requests\TenantRequest;
use Illuminate\Validation\Rule;

/**
 * Relatório personalizado: grupos em ordem; cada um é uma soma (categorias, impostos e subgrupos) ou um resultado
 * (acumulado dos grupos acima). Imposto é `due:chave` (a pagar) ou `retained:chave` (retido).
 */
class ReportLayoutRequest extends TenantRequest
{
    public function rules(): array
    {
        $current = $this->route('uuid') === null ? null : ReportLayout::query()->where('uuid', $this->route('uuid'))->value('id');
        $taxes = [];
        foreach (array_keys(TaxRetention::LABELS) as $key) {
            array_push($taxes, "due:{$key}", "retained:{$key}");
        }
        $category = ['uuid', Rule::exists('financial_categories', 'uuid')->where('tenant_id', $this->tenantId())];

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('report_layouts', 'name')->where('tenant_id', $this->tenantId())->ignore($current)],
            'income_tax' => ['required', Rule::in(['detail', 'net'])],
            'expense_tax' => ['required', Rule::in(['detail', 'gross'])],
            'structure' => ['required', 'array', 'min:1', 'max:30'],
            'structure.*.name' => ['required', 'string', 'max:100'],
            'structure.*.kind' => ['required', Rule::in(['sum', 'result'])],
            'structure.*.categories' => ['present', 'array', 'max:100'],
            'structure.*.categories.*' => $category,
            'structure.*.taxes' => ['present', 'array'],
            'structure.*.taxes.*' => [Rule::in($taxes)],
            'structure.*.children' => ['present', 'array', 'max:30'],
            'structure.*.children.*.name' => ['required', 'string', 'max:100'],
            'structure.*.children.*.categories' => ['present', 'array', 'max:100'],
            'structure.*.children.*.categories.*' => $category,
            'structure.*.children.*.taxes' => ['present', 'array'],
            'structure.*.children.*.taxes.*' => [Rule::in($taxes)],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nome', 'structure' => 'grupos', 'structure.*.name' => 'nome do grupo', 'structure.*.children.*.name' => 'nome do subgrupo'];
    }
}
