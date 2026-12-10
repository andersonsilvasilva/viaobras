<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\EmployeeAttendance;
use App\Modules\Hr\Http\Requests\AttendanceRequest;
use App\Modules\Hr\Services\DailyControl;
use App\Modules\Registry\Services\RegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** RH: controle diário de presença. */
class AttendanceController extends Controller
{
    public function __construct(private readonly DailyControl $control, private readonly RegistryService $registry) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']], attributes: ['date' => 'data']);

        return response()->json(['data' => $this->control->day($request->user(), $data['date'])]);
    }

    public function save(AttendanceRequest $request): JsonResponse
    {
        $data = $request->payload();
        $current = EmployeeAttendance::query()->where('employee_id', $data['employee_id'])->whereDate('date', $data['date'])->first();
        $item = $current === null
            ? $this->registry->create(new EmployeeAttendance, $data, $request->user())
            : $this->registry->update($current, array_diff_key($data, ['date' => true]), $request->user());

        return response()->json(['data' => ['id' => $item->id]]);
    }

    /** Apaga justificativa e observação; os arquivos continuam em Documentos. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = EmployeeAttendance::query()->findOrFail($id);
        DB::transaction(function () use ($item, $request) {
            DocumentLink::query()->where('linkable_type', 'employee_attendance')->where('linkable_id', $item->id)->delete();
            $this->registry->delete($item, $request->user());
        });

        return response()->json(null, 204);
    }
}
