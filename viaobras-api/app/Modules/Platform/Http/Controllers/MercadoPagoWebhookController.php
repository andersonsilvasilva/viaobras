<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Services\Billing\MercadoPagoClient;
use App\Modules\Platform\Services\Billing\PaymentProviderSettings;
use App\Modules\Platform\Services\Billing\SettlementService;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Aviso (webhook) do Mercado Pago. Público, mas só vale com a assinatura do aviso conferida com o segredo cadastrado:
 * sem segredo cadastrado, sem assinatura ou com assinatura errada, recusa (401). O aviso só diz QUE houve mudança: o
 * pagamento é sempre consultado na API do Mercado Pago antes de qualquer baixa.
 */
class MercadoPagoWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentProviderSettings $provider,
        private readonly MercadoPagoClient $client,
        private readonly SettlementService $settlement,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = $this->provider->secret();
        $token = $this->provider->token();
        if ($secret === null || $token === null || ! $this->validSignature($request, $secret)) {
            return response()->json(['error' => ['code' => 'invalid_signature', 'message' => 'Assinatura inválida.']], 401);
        }

        $type = (string) ($request->input('type') ?? $request->query('type') ?? $request->query('topic') ?? '');
        $paymentId = (string) ($request->query('data_id') ?? $request->input('data.id') ?? '');
        if (! in_array($type, ['payment', ''], true) || ! preg_match('/^\d{1,20}$/', $paymentId)) {
            return response()->json(['data' => ['result' => SettlementService::IGNORED]]);
        }

        try {
            $payment = $this->client->payment($token, $paymentId);
        } catch (ApiException $e) {
            Log::warning('Aviso do Mercado Pago: não foi possível consultar o pagamento', ['code' => $e->errorCode]);

            // o Mercado Pago repete o aviso quando a resposta não é 2xx
            return response()->json(['error' => ['code' => 'provider_unavailable', 'message' => 'Tente de novo.']], 503);
        }

        return response()->json(['data' => ['result' => $this->settlement->settle($payment)]]);
    }

    /** Manifesto do Mercado Pago: id:{data.id};request-id:{x-request-id};ts:{ts}; assinado com HMAC SHA-256. */
    private function validSignature(Request $request, string $secret): bool
    {
        $header = (string) $request->header('x-signature', '');
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[trim($key)] = trim($value);
        }
        if (empty($parts['ts']) || empty($parts['v1']) || ! ctype_digit($parts['ts'])) {
            return false;
        }

        // o PHP troca o ponto por sublinhado nos nomes da consulta: `data.id` chega como `data_id`
        $dataId = (string) ($request->query('data_id') ?? '');
        $requestId = (string) $request->header('x-request-id', '');
        $manifest = ($dataId !== '' ? 'id:'.(ctype_alnum($dataId) ? strtolower($dataId) : $dataId).';' : '')
            .($requestId !== '' ? "request-id:{$requestId};" : '')
            ."ts:{$parts['ts']};";

        return hash_equals(hash_hmac('sha256', $manifest, $secret), strtolower($parts['v1']));
    }
}
