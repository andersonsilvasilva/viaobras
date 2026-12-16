<?php

namespace App\Modules\Platform\Services\Backup;

use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use Carbon\CarbonImmutable;

/**
 * Ponte entre o app e o backup do servidor. O app NÃO executa nada no servidor: só deixa um pedido em uma pasta
 * compartilhada (`requests/pedido.json`) e lê o que o servidor devolve (`status.json` e `snapshots.json`). Um script do
 * próprio servidor (viaobras-backup-bridge.sh, a cada minuto) atende o pedido com comandos fixos. O conteúdo vindo do
 * servidor é tratado como dado: só texto, com tamanho limitado.
 */
final class BackupBridge
{
    public const ACTIONS = ['run', 'restore-test'];

    public function __construct(private readonly AuditLogger $audit) {}

    private function path(string $file = ''): string
    {
        return rtrim((string) config('viaobras.backup.bridge_path'), '/\\').($file === '' ? '' : DIRECTORY_SEPARATOR.$file);
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $status = $this->read('status.json');
        $snapshots = $this->read('snapshots.json');
        $pending = $this->read('requests'.DIRECTORY_SEPARATOR.'pedido.json');
        $stale = (int) config('viaobras.backup.stale_minutes');

        $pendingAt = is_array($pending) ? $this->date($pending['requested_at'] ?? null) : null;

        return [
            'connected' => is_array($status),
            'updated_at' => is_array($status) ? $this->date($status['updated_at'] ?? null) : null,
            'last_backup_at' => $this->date($status['last_backup_at'] ?? null),
            'last_failure_at' => $this->date($status['last_failure_at'] ?? null),
            'last_integrity_at' => $this->date($status['last_integrity_at'] ?? null),
            'running' => $this->action($status['running']['action'] ?? null),
            'last_request' => is_array($status['last_request'] ?? null) ? [
                'action' => $this->action($status['last_request']['action'] ?? null),
                'finished_at' => $this->date($status['last_request']['finished_at'] ?? null),
                'ok' => (bool) ($status['last_request']['ok'] ?? false),
                'message' => $this->text($status['last_request']['message'] ?? null),
            ] : null,
            'pending' => $pendingAt === null ? null : [
                'action' => $this->action($pending['action'] ?? null),
                'requested_at' => $pendingAt,
                'unanswered' => CarbonImmutable::parse($pendingAt)->diffInMinutes(now(), true) >= $stale,
            ],
            'snapshots_updated_at' => is_array($snapshots) ? $this->date($snapshots['updated_at'] ?? null) : null,
            'snapshots' => collect(is_array($snapshots) ? ($snapshots['items'] ?? []) : [])->take(60)
                ->map(fn ($s) => ['id' => $this->text($s['id'] ?? null, 16), 'time' => $this->date($s['time'] ?? null)])
                ->filter(fn (array $s) => $s['id'] !== null && $s['time'] !== null)->values()->all(),
        ];
    }

    /** Registra o pedido; o servidor o atende em até 1 minuto. */
    public function request(User $actor, string $action): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw ApiException::unprocessable('invalid_action', 'Ação inválida.');
        }
        $dir = $this->path('requests');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw ApiException::unprocessable('backup_unavailable', 'A pasta de comunicação com o backup não está disponível.');
        }
        $status = $this->status();
        if ($status['pending'] !== null || $status['running'] !== null) {
            throw ApiException::conflict('backup_busy', 'Já existe um pedido em andamento. Aguarde terminar.');
        }
        $min = (int) config('viaobras.backup.min_interval_minutes');
        $last = $this->read('last-request.json');
        $lastAt = is_array($last) ? $this->date($last['at'] ?? null) : null;
        if ($lastAt !== null && CarbonImmutable::parse($lastAt)->diffInMinutes(now(), true) < $min) {
            throw new ApiException(429, 'backup_too_soon', "Aguarde {$min} minutos entre um pedido e outro.");
        }

        $now = now()->utc()->toIso8601String();
        $this->write('requests'.DIRECTORY_SEPARATOR.'pedido.json', ['action' => $action, 'requested_at' => $now, 'requested_by' => $actor->uuid]);
        $this->write('last-request.json', ['at' => $now]);
        $this->audit->record($action === 'run' ? AuditEvent::BACKUP_REQUESTED : AuditEvent::BACKUP_RESTORE_TEST_REQUESTED,
            userId: $actor->getKey(), metadata: ['action' => $action]);
    }

    /** @return array<string, mixed>|null */
    private function read(string $file): ?array
    {
        $path = $this->path($file);
        if (! is_file($path) || filesize($path) > 262144) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        $path = $this->path($file);
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, json_encode($data)) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw ApiException::unprocessable('backup_unavailable', 'Não foi possível registrar o pedido de backup.');
        }
        @chmod($path, 0664);
    }

    private function action(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::ACTIONS, true) ? $value : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 40) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function text(mixed $value, int $max = 400): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_substr(preg_replace('/[^\P{C}\n]/u', '', $value) ?? '', 0, $max);
    }
}
