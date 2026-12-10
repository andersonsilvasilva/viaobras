<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Modules\Finance\Services\Stages;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Etapas de uma obra para o lançamento: as do orçamento e as do planejamento. */
class StageController extends Controller
{
    public function index(Request $request, ProjectAccess $projects, Stages $stages): JsonResponse
    {
        $uuid = $request->validate(['project_uuid' => ['required', 'uuid']])['project_uuid'];
        $project = Project::query()->where('uuid', $uuid)->firstOrFail();
        if (! $projects->allows($request->user(), $project, 'view')) {
            throw ApiException::notFound();
        }

        return response()->json(['data' => ['base' => $stages->base($project->id), 'planning' => $stages->planning($project->id)]]);
    }
}
