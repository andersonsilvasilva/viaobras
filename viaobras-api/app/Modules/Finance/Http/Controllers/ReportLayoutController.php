<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ReportLayout;
use App\Modules\Finance\Http\Requests\ReportLayoutRequest;
use App\Modules\Finance\Services\StandardReport;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cadastro dos relatórios personalizados. */
class ReportLayoutController extends Controller
{
    public function __construct(private readonly RegistryService $registry) {}

    public function index(StandardReport $standard): JsonResponse
    {
        $standard->sync();

        return response()->json(['data' => ReportLayout::query()->orderBy('name')->get()->map(fn (ReportLayout $l) => $this->present($l))->all()]);
    }

    public function store(ReportLayoutRequest $request): JsonResponse
    {
        $layout = $this->registry->create(new ReportLayout, $request->validated(), $request->user());

        return response()->json(['data' => $this->present($layout)], 201);
    }

    public function update(ReportLayoutRequest $request, string $uuid): JsonResponse
    {
        $current = $this->find($uuid);
        if ($current->name === StandardReport::NAME && $request->validated('name', $current->name) !== StandardReport::NAME) {
            throw new DomainRuleException('O modelo padrão não muda de nome. Crie um relatório novo para ter outro.');
        }

        $layout = $this->registry->update($current, $request->validated(), $request->user());

        return response()->json(['data' => $this->present($layout)]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $layout = $this->find($uuid);
        if ($layout->name === StandardReport::NAME) {
            throw new DomainRuleException('O modelo padrão não pode ser excluído.');
        }
        $this->registry->delete($layout, $request->user());

        return response()->json(null, 204);
    }

    private function find(string $uuid): ReportLayout
    {
        return ReportLayout::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(ReportLayout $layout): array
    {
        return [...$layout->only(['uuid', 'name', 'structure', 'income_tax', 'expense_tax']), 'standard' => $layout->name === StandardReport::NAME];
    }
}
