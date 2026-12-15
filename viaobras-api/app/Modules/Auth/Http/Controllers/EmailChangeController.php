<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Services\EmailChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Troca do e-mail de acesso: o pedido exige login e senha atual; a confirmação é pelo link enviado ao e-mail novo. */
class EmailChangeController extends Controller
{
    public function __construct(private readonly EmailChangeService $changes) {}

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'current_password' => ['required', 'string', 'max:200'],
        ]);

        $this->changes->request($request->user(), $data['email'], $data['current_password']);

        return response()->json(['message' => 'Enviamos um link de confirmação para o novo e-mail. O e-mail de acesso só muda depois que você abrir o link.'], 202);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);

        return response()->json(['message' => 'E-mail de acesso alterado. Entre com o novo e-mail.', 'email' => $this->changes->confirm($data['token'])]);
    }
}
