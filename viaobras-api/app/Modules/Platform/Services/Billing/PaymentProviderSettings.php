<?php

namespace App\Modules\Platform\Services\Billing;

use App\Models\PlatformPaymentSetting;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Credenciais do Mercado Pago da plataforma. O token só é gravado depois de o Mercado Pago aceitá-lo; token e segredo
 * ficam cifrados, aparecem mascarados e jamais entram na auditoria, em log ou na resposta da API.
 */
final class PaymentProviderSettings
{
    public const PROVIDER = 'mercadopago';

    public function __construct(private readonly MercadoPagoClient $client, private readonly AuditLogger $audit) {}

    public static function webhookUrl(): string
    {
        return rtrim((string) config('viaobras.frontend_url'), '/').'/api/v1/webhooks/mercadopago';
    }

    /** @return array<string, mixed> situação atual, sem token nem segredo */
    public function status(): array
    {
        $setting = $this->row();

        return [
            'provider' => self::PROVIDER,
            'configured' => $setting !== null,
            'active' => $setting?->active ?? false,
            'account_label' => $setting?->account_label,
            'token_hint' => $setting === null ? null : '••••'.substr($this->safe(fn () => $setting->access_token) ?? '', -4),
            'webhook_secret_set' => $setting !== null && $setting->webhook_secret !== null,
            'last_checked_at' => $setting?->last_checked_at?->toIso8601String(),
            'webhook_url' => self::webhookUrl(),
        ];
    }

    /** Pronto para cobrar: token válido guardado e segredo do aviso cadastrado. */
    public function ready(): bool
    {
        $setting = $this->row();

        return $setting !== null && $setting->active && $setting->webhook_secret !== null && $this->token() !== null;
    }

    public function token(): ?string
    {
        $setting = $this->row();

        return $setting === null || ! $setting->active ? null : $this->safe(fn () => $setting->access_token);
    }

    public function secret(): ?string
    {
        $setting = $this->row();

        return $setting === null || ! $setting->active ? null : $this->safe(fn () => $setting->webhook_secret);
    }

    public function save(User $actor, ?string $token, ?string $secret): void
    {
        $token = $token === null ? null : trim($token);
        $secret = $secret === null ? null : trim($secret);
        $current = $this->row();

        if (($token === null || $token === '') && $current === null) {
            throw ApiException::unprocessable('token_required', 'Informe o Access Token do Mercado Pago.');
        }

        $label = $current?->account_label;
        if ($token !== null && $token !== '') {
            $label = $this->client->account($token)['label'];
        }

        DB::transaction(function () use ($actor, $token, $secret, $current, $label): void {
            $setting = $current ?? new PlatformPaymentSetting;
            $setting->forceFill(array_filter([
                'provider' => self::PROVIDER,
                'access_token' => $token !== null && $token !== '' ? $token : null,
                'webhook_secret' => $secret !== null && $secret !== '' ? $secret : null,
            ], fn ($v) => $v !== null) + ['account_label' => $label, 'active' => true, 'last_checked_at' => ($token !== null && $token !== '') ? now() : $current?->last_checked_at]);
            $setting->save();

            // sem token nem segredo na auditoria: só o que mudou
            $this->audit->record(AuditEvent::BILLING_PROVIDER_CONFIGURED, userId: $actor->getKey(), entityType: 'payment_provider', entityId: $setting->getKey(),
                new: ['provider' => self::PROVIDER, 'token_changed' => $token !== null && $token !== '', 'secret_changed' => $secret !== null && $secret !== '', 'account' => $label],
                metadata: ['source' => 'platform']);
        });
    }

    public function remove(User $actor): void
    {
        $current = $this->row();
        if ($current === null) {
            throw ApiException::notFound('O Mercado Pago não está configurado.');
        }

        DB::transaction(function () use ($actor, $current): void {
            $id = $current->getKey();
            $current->delete();
            $this->audit->record(AuditEvent::BILLING_PROVIDER_REMOVED, userId: $actor->getKey(), entityType: 'payment_provider', entityId: $id,
                old: ['provider' => self::PROVIDER], metadata: ['source' => 'platform']);
        });
    }

    private function row(): ?PlatformPaymentSetting
    {
        return PlatformPaymentSetting::query()->where('provider', self::PROVIDER)->first();
    }

    /** Chave da aplicação trocada: trata como não configurado, sem expor nada. */
    private function safe(callable $read): ?string
    {
        try {
            return $read();
        } catch (DecryptException) {
            Log::error('Credenciais do Mercado Pago não puderam ser decifradas.');

            return null;
        }
    }
}
