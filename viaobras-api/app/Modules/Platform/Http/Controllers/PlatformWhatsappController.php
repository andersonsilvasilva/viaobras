<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Notifications\Services\WhatsappGateway;
use App\Modules\Notifications\Support\PhoneNumber;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Plataforma → WhatsApp: situação do celular do ViaObras, QR Code para conectar e desconectar. Só a plataforma. */
class PlatformWhatsappController extends Controller
{
    public function __construct(private readonly WhatsappGateway $whatsapp, private readonly AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        $state = $this->whatsapp->state();
        $payload = ['configured' => $this->whatsapp->configured(), 'state' => $state, 'owner' => null, 'qr' => null, 'code' => null];

        if ($state === 'open') {
            $owner = $this->whatsapp->owner();
            $payload['owner'] = $owner === null ? null : PhoneNumber::pretty($owner);
        } elseif ($state !== 'unavailable' && $request->boolean('qr')) {
            try {
                ['qr' => $payload['qr'], 'code' => $payload['code']] = $this->whatsapp->qr();
            } catch (Throwable) {
                // sem QR agora: a tela tenta de novo
            }
        }

        return response()->json(['data' => $payload]);
    }

    /** Testa a conexão: manda uma mensagem para o celular do administrador (ou, sem ele, para o próprio celular conectado). */
    public function test(Request $request): JsonResponse
    {
        if ($this->whatsapp->state() !== 'open') {
            throw ApiException::unprocessable('whatsapp_off', 'O celular não está conectado no momento.');
        }
        $to = $request->user()->whatsapp_phone ?: $this->whatsapp->owner();
        if (blank($to)) {
            throw ApiException::unprocessable('no_phone', 'Não foi possível descobrir para qual número enviar o teste. Informe o seu celular em Meus avisos.');
        }
        try {
            $this->whatsapp->send($to, '*ViaObras* — Teste de conexão: o WhatsApp está pronto para enviar avisos.');
        } catch (Throwable) {
            throw ApiException::unprocessable('whatsapp_failed', 'A mensagem de teste não pôde ser enviada agora.');
        }

        return response()->json(['data' => ['sent_to' => PhoneNumber::pretty($to)]]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password:web']], [], ['current_password' => 'sua senha']);
        try {
            $this->whatsapp->logout();
        } catch (Throwable) {
            return response()->json(['error' => ['code' => 'whatsapp_failed', 'message' => 'Não foi possível desconectar agora.']], 422);
        }
        $this->audit->record(AuditEvent::WHATSAPP_DISCONNECTED, tenantId: null, userId: $request->user()->getKey(), entityType: 'whatsapp', entityId: null);

        return $this->show($request);
    }
}
