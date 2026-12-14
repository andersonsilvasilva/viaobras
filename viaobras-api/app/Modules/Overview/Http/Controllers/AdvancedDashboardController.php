<?php

namespace App\Modules\Overview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Overview\Services\AdvancedDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdvancedDashboardController extends Controller
{
    public function __invoke(Request $request, AdvancedDashboardService $dashboard): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'required_with:from'],
            'project_uuid' => ['nullable', 'uuid'],
        ], [], ['from' => 'início', 'to' => 'fim', 'project_uuid' => 'obra']);

        return response()->json(['data' => $dashboard->for($request->user(), $data['from'] ?? null, $data['to'] ?? null, $data['project_uuid'] ?? null)]);
    }
}
