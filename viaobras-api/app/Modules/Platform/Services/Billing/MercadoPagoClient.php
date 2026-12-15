<?php

namespace App\Modules\Platform\Services\Billing;

use App\Modules\Shared\Exceptions\ApiException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente enxuto da API do Mercado Pago (cliente HTTP do Laravel, sem biblioteca nova). O token vem sempre por
 * parâmetro e nunca aparece em mensagem de erro, log ou auditoria. A chave de idempotência (fixa por cobrança e
 * tentativa) impede que uma nova tentativa de rede gere dois pagamentos.
 */
final class MercadoPagoClient
{
    private const BASE = 'https://api.mercadopago.com';

    /** @return array{id: string, label: string} conta dona do token */
    public function account(string $token): array
    {
        $data = $this->send($token, fn (PendingRequest $http) => $http->get(self::BASE.'/users/me'), 'Não foi possível validar o token no Mercado Pago.');

        return ['id' => (string) ($data['id'] ?? ''), 'label' => mb_substr((string) ($data['nickname'] ?? $data['email'] ?? 'Conta Mercado Pago'), 0, 120)];
    }

    /** @return array{id: string, status: string, qr_code: string, qr_code_base64: ?string} */
    public function createPix(string $token, string $amount, string $description, string $reference, string $payerEmail, CarbonInterface $expiresAt, string $notificationUrl, string $idempotencyKey): array
    {
        $data = $this->send($token, fn (PendingRequest $http) => $http->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->post(self::BASE.'/v1/payments', [
            'transaction_amount' => (float) $amount,
            'description' => $description,
            'payment_method_id' => 'pix',
            'external_reference' => $reference,
            'notification_url' => $notificationUrl,
            'date_of_expiration' => $expiresAt->format('Y-m-d\TH:i:s.vP'),
            'payer' => ['email' => $payerEmail],
        ]), 'O Mercado Pago não aceitou gerar o PIX.');

        $transaction = $data['point_of_interaction']['transaction_data'] ?? [];
        if (empty($transaction['qr_code'])) {
            throw ApiException::unprocessable('mercadopago_no_qr', 'O Mercado Pago não devolveu o código do PIX.');
        }

        return ['id' => (string) $data['id'], 'status' => (string) ($data['status'] ?? ''), 'qr_code' => (string) $transaction['qr_code'], 'qr_code_base64' => $transaction['qr_code_base64'] ?? null];
    }

    /** @return array{id: string, checkout_url: string} link de pagamento hospedado no Mercado Pago (cartão, PIX e outros) */
    public function createPreference(string $token, string $title, string $amount, string $reference, string $payerEmail, CarbonInterface $expiresAt, string $notificationUrl, string $backUrl, string $idempotencyKey): array
    {
        $data = $this->send($token, fn (PendingRequest $http) => $http->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->post(self::BASE.'/checkout/preferences', [
            'items' => [['title' => mb_substr($title, 0, 120), 'quantity' => 1, 'currency_id' => 'BRL', 'unit_price' => (float) $amount]],
            'external_reference' => $reference,
            'notification_url' => $notificationUrl,
            'payer' => ['email' => $payerEmail],
            'back_urls' => ['success' => $backUrl, 'pending' => $backUrl, 'failure' => $backUrl],
            'expires' => true,
            'expiration_date_to' => $expiresAt->format('Y-m-d\TH:i:s.vP'),
            'binary_mode' => false,
        ]), 'O Mercado Pago não aceitou gerar o link de pagamento.');

        $url = (string) ($data['init_point'] ?? '');
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            throw ApiException::unprocessable('mercadopago_no_link', 'O Mercado Pago não devolveu o link de pagamento.');
        }

        return ['id' => (string) $data['id'], 'checkout_url' => $url];
    }

    /** @return array<string, mixed> */
    public function payment(string $token, string $paymentId): array
    {
        return $this->send($token, fn (PendingRequest $http) => $http->get(self::BASE.'/v1/payments/'.rawurlencode($paymentId)), 'Não foi possível consultar o pagamento no Mercado Pago.');
    }

    /** @return list<array<string, mixed>> pagamentos da referência, do mais novo ao mais antigo */
    public function searchByReference(string $token, string $reference): array
    {
        $data = $this->send($token, fn (PendingRequest $http) => $http->get(self::BASE.'/v1/payments/search', ['external_reference' => $reference, 'sort' => 'date_created', 'criteria' => 'desc', 'limit' => 20]), 'Não foi possível consultar os pagamentos no Mercado Pago.');

        return array_values($data['results'] ?? []);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(string $token, callable $call, string $failure): array
    {
        try {
            $response = $call(Http::withToken($token)->acceptJson()->asJson()->timeout(20));
        } catch (ConnectionException) {
            throw ApiException::unprocessable('mercadopago_unreachable', 'Não foi possível falar com o Mercado Pago agora. Tente de novo em instantes.');
        }

        if ($response->failed()) {
            $detail = $response->json('cause.0.description') ?? $response->json('message');
            $message = $response->status() === 401 ? 'O Mercado Pago recusou o token. Confira o Access Token.' : $failure.($detail ? ' ('.mb_substr((string) $detail, 0, 160).')' : '');
            throw ApiException::unprocessable('mercadopago_error', $message);
        }

        return $response->json() ?? [];
    }
}
