<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Services\Ai\AiSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plataforma → IA (só o administrador da plataforma): chave da Anthropic e modelo. A chave nunca volta na resposta. */
class PlatformAiController extends Controller
{
    public function __construct(private readonly AiSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->status()]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate(['api_key' => ['nullable', 'string', 'min:20', 'max:300'], 'model' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/']]);
        $this->settings->save($request->user(), $data['api_key'] ?? null, $data['model'] ?? null);

        return response()->json(['data' => $this->settings->status()]);
    }

    public function remove(Request $request): JsonResponse
    {
        $this->settings->remove($request->user());

        return response()->json(['data' => $this->settings->status()]);
    }
}
