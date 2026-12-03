<?php

namespace App\Modules\Overview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Overview\Services\OverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OverviewController extends Controller
{
    public function __invoke(Request $request, OverviewService $overview): JsonResponse
    {
        return response()->json(['data' => $overview->for($request->user())]);
    }
}
