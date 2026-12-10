<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Services\Timesheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HrController extends Controller
{
    public function __construct(private readonly Timesheet $timesheet) {}

    public function timesheet(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'project_uuid' => ['sometimes', 'nullable', 'uuid'],
        ], attributes: ['from' => 'data inicial', 'to' => 'data final', 'project_uuid' => 'obra']);

        return response()->json(['data' => $this->timesheet->report($request->user(), $data['from'], $data['to'], $data['project_uuid'] ?? null)]);
    }
}
