<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\ReportHeader;
use App\Modules\Finance\Services\ReportSpreadsheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Gera o Excel do relatório que está na tela: a tela manda os quadros, aqui só se formata (nada é consultado). */
class ReportExportController extends Controller
{
    public function header(Request $request, ReportHeader $header): JsonResponse
    {
        $filters = $request->validate(['company_uuid' => ['nullable', 'uuid']]);

        return response()->json(['data' => $header->for($filters['company_uuid'] ?? null, $request->user())]);
    }

    public function xlsx(Request $request, ReportSpreadsheet $spreadsheet, ReportHeader $header): BinaryFileResponse
    {
        $report = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'company_uuid' => ['nullable', 'uuid'],
            'details' => ['sometimes', 'array', 'max:10'],
            'details.*' => ['required', 'string', 'max:300'],
            'tables' => ['required', 'array', 'min:1', 'max:60'],
            'tables.*.title' => ['present', 'nullable', 'string', 'max:200'],
            'tables.*.columns' => ['present', 'array', 'max:70'],
            'tables.*.columns.*' => ['required', 'string', 'max:60'],
            'tables.*.rows' => ['present', 'array', 'max:2000'],
            'tables.*.rows.*.label' => ['required', 'string', 'max:250'],
            'tables.*.rows.*.cells' => ['present', 'array', 'max:70'],
            'tables.*.rows.*.cells.*' => ['nullable', 'string', 'max:60'],
            'tables.*.rows.*.strong' => ['sometimes', 'boolean'],
            'tables.*.rows.*.indent' => ['sometimes', 'nullable', 'integer', 'between:0,5'],
        ]);
        $report['tables'] = array_map(fn (array $t) => [...$t, 'title' => (string) $t['title']], $report['tables']);

        $report['header'] = $header->for($report['company_uuid'] ?? null, $request->user());

        $path = tempnam(sys_get_temp_dir(), 'rel').'.xlsx';
        $spreadsheet->render($report, $path);

        return response()->download($path, 'relatorio-viaobras.xlsx')->deleteFileAfterSend();
    }
}
