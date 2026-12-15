<?php

namespace App\Modules\Platform\Services\Ai;

use App\Models\PlatformAiSetting;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Chave da IA da plataforma. Só é gravada depois de a Anthropic aceitá-la; fica cifrada, aparece mascarada e jamais
 * entra na auditoria, em log ou na resposta da API.
 */
final class AiSettings
{
    public const PROVIDER = 'anthropic';

    public function __construct(private readonly AnthropicClient $client, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> situação atual, sem a chave */
    public function status(): array
    {
        $row = $this->row();

        return [
            'provider' => self::PROVIDER,
            'configured' => $row !== null,
            'active' => $row?->active ?? false,
            'key_hint' => $row === null ? null : '••••'.substr($this->safe(fn () => $row->api_key) ?? '', -4),
            'model' => $row?->model ?? config('viaobras.ai.model'),
            'last_checked_at' => $row?->last_checked_at?->toIso8601String(),
        ];
    }

    public function ready(): bool
    {
        return $this->key() !== null;
    }

    public function key(): ?string
    {
        $row = $this->row();

        return $row === null || ! $row->active ? null : $this->safe(fn () => $row->api_key);
    }

    public function model(): string
    {
        return (string) ($this->row()?->model ?? config('viaobras.ai.model'));
    }

    public function save(User $actor, ?string $key, ?string $model): void
    {
        $key = $key === null ? null : trim($key);
        $current = $this->row();
        if (($key === null || $key === '') && $current === null) {
            throw ApiException::unprocessable('key_required', 'Informe a chave da IA.');
        }
        $changedKey = $key !== null && $key !== '';
        if ($changedKey) {
            $this->client->check($key);
        }

        DB::transaction(function () use ($actor, $key, $model, $current, $changedKey): void {
            $row = $current ?? new PlatformAiSetting;
            $row->forceFill(array_filter([
                'provider' => self::PROVIDER,
                'api_key' => $changedKey ? $key : null,
                'model' => $model !== null && trim($model) !== '' ? trim($model) : ($current === null ? config('viaobras.ai.model') : null),
            ], fn ($v) => $v !== null) + ['active' => true, 'last_checked_at' => $changedKey ? now() : $current?->last_checked_at]);
            $row->save();

            $this->audit->record(AuditEvent::AI_PROVIDER_CONFIGURED, userId: $actor->getKey(), entityType: 'ai_provider', entityId: $row->getKey(),
                new: ['provider' => self::PROVIDER, 'key_changed' => $changedKey, 'model' => $row->model], metadata: ['source' => 'platform']);
        });
    }

    public function remove(User $actor): void
    {
        $current = $this->row() ?? throw ApiException::notFound('A IA não está configurada.');

        DB::transaction(function () use ($actor, $current): void {
            $id = $current->getKey();
            $current->delete();
            $this->audit->record(AuditEvent::AI_PROVIDER_REMOVED, userId: $actor->getKey(), entityType: 'ai_provider', entityId: $id,
                old: ['provider' => self::PROVIDER], metadata: ['source' => 'platform']);
        });
    }

    private function row(): ?PlatformAiSetting
    {
        return PlatformAiSetting::query()->where('provider', self::PROVIDER)->first();
    }

    private function safe(callable $read): ?string
    {
        try {
            return $read();
        } catch (DecryptException) {
            Log::error('A chave da IA não pôde ser decifrada.');

            return null;
        }
    }
}
