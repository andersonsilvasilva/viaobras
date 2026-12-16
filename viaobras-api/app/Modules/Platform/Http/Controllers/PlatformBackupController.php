<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Services\Backup\BackupBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plataforma → Backup (só o administrador da plataforma): situação, lista de cópias e pedido de backup ou de teste de restauração. */
class PlatformBackupController extends Controller
{
    public function __construct(private readonly BackupBridge $bridge) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->bridge->status()]);
    }

    public function run(Request $request): JsonResponse
    {
        return $this->ask($request, 'run');
    }

    public function restoreTest(Request $request): JsonResponse
    {
        return $this->ask($request, 'restore-test');
    }

    private function ask(Request $request, string $action): JsonResponse
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password:web']], [], ['current_password' => 'sua senha']);
        $this->bridge->request($request->user(), $action);

        return response()->json(['data' => $this->bridge->status()], 202);
    }
}
