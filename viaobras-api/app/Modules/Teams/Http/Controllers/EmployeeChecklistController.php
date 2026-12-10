<?php

namespace App\Modules\Teams\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Teams\Http\Requests\ChecklistRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** RH: ficha de documentos do funcionário. Dados pessoais: todas as rotas exigem `employees.manage`. */
class EmployeeChecklistController extends Controller
{
    public function __construct(private readonly RegistryService $registry) {}

    /** Os documentos padrão (preenchidos ou não) seguidos dos acrescentados pela organização. */
    public function index(string $uuid): JsonResponse
    {
        $saved = EmployeeDocument::query()->where('employee_id', $this->employee($uuid)->id)->orderBy('id')->get();
        $files = DocumentLink::query()->where('linkable_type', 'employee_document')->whereIn('linkable_id', $saved->modelKeys())
            ->selectRaw('linkable_id, count(*) as total')->groupBy('linkable_id')->pluck('total', 'linkable_id');
        $byName = $saved->keyBy(fn (EmployeeDocument $d) => mb_strtolower($d->name));

        $items = collect(EmployeeDocument::DEFAULT_NAMES)
            ->map(fn (string $name) => $this->item($name, $byName->pull(mb_strtolower($name)), $files, true))
            ->concat($byName->values()->map(fn (EmployeeDocument $d) => $this->item($d->name, $d, $files, false)));

        return response()->json(['data' => $items->all()]);
    }

    public function save(ChecklistRequest $request, string $uuid): JsonResponse
    {
        $employee = $this->employee($uuid);
        $data = $request->payload();
        $current = EmployeeDocument::query()->where('employee_id', $employee->id)->where('name', $data['name'])->first();
        $item = $current === null
            ? $this->registry->create(new EmployeeDocument, [...$data, 'employee_id' => $employee->id], $request->user())
            : $this->registry->update($current, $data, $request->user());

        return response()->json(['data' => ['id' => $item->id]]);
    }

    /** Apaga o preenchimento do item; os arquivos continuam em Documentos. */
    public function destroy(Request $request, string $uuid, int $id): JsonResponse
    {
        $item = EmployeeDocument::query()->where('employee_id', $this->employee($uuid)->id)->findOrFail($id);
        DB::transaction(function () use ($item, $request) {
            DocumentLink::query()->where('linkable_type', 'employee_document')->where('linkable_id', $item->id)->delete();
            $this->registry->delete($item, $request->user());
        });

        return response()->json(null, 204);
    }

    private function employee(string $uuid): Employee
    {
        return Employee::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function item(string $name, ?EmployeeDocument $saved, $files, bool $default): array
    {
        return [
            'id' => $saved?->id,
            'name' => $saved?->name ?? $name,
            'description' => $saved?->description,
            'expires_at' => $saved?->expires_at?->toDateString(),
            'expired' => $saved?->expires_at !== null && $saved->expires_at->isBefore(today()),
            'checked' => (bool) $saved?->checked,
            'files_count' => (int) ($files[$saved?->id] ?? 0),
            'removed' => (bool) $saved?->removed,
            'default' => $default,
        ];
    }
}
