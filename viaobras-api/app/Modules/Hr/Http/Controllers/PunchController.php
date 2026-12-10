<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeePunch;
use App\Modules\Hr\Http\Requests\PunchRequest;
use App\Modules\Hr\Services\PunchSheet;
use App\Modules\Registry\Services\RegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** RH: folha de ponto. */
class PunchController extends Controller
{
    public function __construct(private readonly PunchSheet $sheet, private readonly RegistryService $registry) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['employee_uuid' => ['required', 'uuid'], 'month' => ['required', 'date_format:Y-m']], attributes: ['employee_uuid' => 'funcionário', 'month' => 'mês']);
        $employee = Employee::query()->where('uuid', $data['employee_uuid'])->firstOrFail();

        return response()->json(['data' => $this->sheet->month($employee, $data['month'])]);
    }

    public function save(PunchRequest $request): JsonResponse
    {
        $data = $request->payload();
        $current = EmployeePunch::query()->where('employee_id', $data['employee_id'])->whereDate('date', $data['date'])->first();
        $item = $current === null
            ? $this->registry->create(new EmployeePunch, $data, $request->user())
            : $this->registry->update($current, array_diff_key($data, ['date' => true]), $request->user());

        return response()->json(['data' => ['id' => $item->id]]);
    }
}
