<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Services\WhatsappGateway;
use App\Modules\Notifications\Support\NoticeKinds;
use App\Modules\Notifications\Support\PhoneNumber;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/** "Meus avisos": cada pessoa informa o próprio celular e escolhe o que recebe por WhatsApp. */
class NotificationPreferenceController extends Controller
{
    public function __construct(private readonly WhatsappGateway $whatsapp) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'whatsapp_phone' => ['nullable', 'string', 'max:30'],
            'whatsapp_types' => ['present', 'array'],
            'whatsapp_types.*' => ['string', Rule::in(NoticeKinds::keys())],
        ], [], ['whatsapp_phone' => 'celular', 'whatsapp_types' => 'avisos']);

        $raw = trim((string) ($data['whatsapp_phone'] ?? ''));
        $phone = $raw === '' ? null : PhoneNumber::normalize($raw);
        if ($raw !== '' && $phone === null) {
            throw ApiException::unprocessable('invalid_phone', 'Informe o celular com DDD, por exemplo (47) 99999-8888.');
        }
        $types = $phone === null ? [] : array_values(array_unique($data['whatsapp_types']));

        $request->user()->forceFill(['whatsapp_phone' => $phone, 'whatsapp_types' => $types])->save();

        return response()->json(['data' => $this->present($request)]);
    }

    /** Manda uma mensagem de teste para o celular informado (só se o WhatsApp do ViaObras estiver ligado). */
    public function test(Request $request): JsonResponse
    {
        $phone = $request->user()->whatsapp_phone;
        if (blank($phone)) {
            throw ApiException::unprocessable('no_phone', 'Salve o seu celular antes de testar.');
        }
        if ($this->whatsapp->state() !== 'open') {
            throw ApiException::unprocessable('whatsapp_off', 'O WhatsApp do ViaObras não está conectado no momento.');
        }
        try {
            $this->whatsapp->send($phone, '*ViaObras* — Mensagem de teste. Você vai receber seus avisos por aqui.');
        } catch (Throwable) {
            throw ApiException::unprocessable('whatsapp_failed', 'Não foi possível enviar a mensagem de teste agora.');
        }

        return response()->json(['message' => 'ok']);
    }

    /** @return array<string, mixed> */
    private function present(Request $request): array
    {
        $user = $request->user();

        return [
            'whatsapp_phone' => PhoneNumber::pretty($user->whatsapp_phone),
            'whatsapp_types' => array_values((array) $user->whatsapp_types),
            'options' => NoticeKinds::options(),
            'whatsapp_available' => $this->whatsapp->configured(),
        ];
    }
}
