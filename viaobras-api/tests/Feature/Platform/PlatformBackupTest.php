<?php

use App\Models\AuditLog;
use App\Modules\Audit\AuditEvent;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Plataforma → Backup: o app só deixa um pedido numa pasta compartilhada e lê o que o servidor devolve. Os testes usam
 * uma pasta temporária no lugar da ponte com o servidor; nenhum comando do servidor é executado.
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    $this->owner = Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);

    $this->bridge = storage_path('framework/testing/backup-bridge-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->bridge);
    config(['viaobras.backup.bridge_path' => $this->bridge]);

    $this->b = new Browser($this);
    $this->b->login($this->root->email)->assertOk();
});

afterEach(fn () => File::deleteDirectory($this->bridge));

function bridgeFile(object $t, string $name, array $data): void
{
    File::ensureDirectoryExists(dirname($t->bridge.'/'.$name));
    file_put_contents($t->bridge.'/'.$name, json_encode($data));
}

it('só o administrador da plataforma vê e pede: o admin de uma organização recebe 403', function () {
    $owner = new Browser($this);
    $owner->login($this->owner->email)->assertOk();

    $owner->get('/api/v1/platform/backup')->assertForbidden();
    $owner->post('/api/v1/platform/backup/run', ['current_password' => Scenario::PASSWORD])->assertForbidden();
    $owner->post('/api/v1/platform/backup/restore-test', ['current_password' => Scenario::PASSWORD])->assertForbidden();
    expect(file_exists($this->bridge.'/requests/pedido.json'))->toBeFalse();
});

it('sem o servidor respondendo, a tela sabe que não há conexão', function () {
    $this->b->get('/api/v1/platform/backup')->assertOk()->assertJsonPath('data.connected', false)
        ->assertJsonPath('data.snapshots', [])->assertJsonPath('data.pending', null);
});

it('mostra a situação e a lista de cópias devolvidas pelo servidor, tratando tudo como texto', function () {
    bridgeFile($this, 'status.json', [
        'updated_at' => '2026-12-16T15:30:00Z', 'last_backup_at' => '2026-12-16T15:16:20Z', 'last_failure_at' => null,
        'last_integrity_at' => '2026-12-16T15:09:13Z', 'running' => null,
        'last_request' => ['action' => 'restore-test', 'finished_at' => '2026-12-16T15:19:08Z', 'ok' => true, 'message' => "ok\x07 restauração comprovada em 55 segundos"],
    ]);
    bridgeFile($this, 'snapshots.json', ['updated_at' => '2026-12-16T15:30:00Z', 'items' => [
        ['id' => 'a1b2c3d4', 'time' => '2026-12-16T15:16:00Z'], ['id' => '<script>', 'time' => 'não é data'], ['id' => 'e5f6a7b8', 'time' => '2026-12-16T09:17:00Z'],
    ]]);

    $this->b->get('/api/v1/platform/backup')->assertOk()
        ->assertJsonPath('data.connected', true)->assertJsonPath('data.last_backup_at', '2026-12-16T15:16:20+00:00')
        ->assertJsonPath('data.last_request.action', 'restore-test')->assertJsonPath('data.last_request.ok', true)
        ->assertJsonPath('data.last_request.message', 'ok restauração comprovada em 55 segundos')
        ->assertJsonCount(2, 'data.snapshots')->assertJsonPath('data.snapshots.0.id', 'a1b2c3d4');
});

it('pedir backup exige a senha, deixa o pedido na pasta, audita e impede pedido repetido', function () {
    $this->b->post('/api/v1/platform/backup/run', [])->assertUnprocessable();
    $this->b->post('/api/v1/platform/backup/run', ['current_password' => 'senha-errada'])->assertUnprocessable();
    expect(file_exists($this->bridge.'/requests/pedido.json'))->toBeFalse();

    $this->b->post('/api/v1/platform/backup/run', ['current_password' => Scenario::PASSWORD])->assertStatus(202)
        ->assertJsonPath('data.pending.action', 'run')->assertJsonPath('data.pending.unanswered', false);
    $pedido = json_decode((string) file_get_contents($this->bridge.'/requests/pedido.json'), true);
    expect($pedido['action'])->toBe('run')->and($pedido['requested_by'])->toBe($this->root->uuid);

    // já existe um pedido esperando o servidor
    $this->b->post('/api/v1/platform/backup/restore-test', ['current_password' => Scenario::PASSWORD])->assertStatus(409);

    $log = AuditLog::query()->where('event', AuditEvent::BACKUP_REQUESTED)->firstOrFail();
    expect($log->user_id)->toBe($this->root->id)->and(json_encode($log->metadata))->not->toContain(Scenario::PASSWORD);
});

it('depois que o servidor atende, só aceita outro pedido passado o intervalo mínimo', function () {
    $this->b->post('/api/v1/platform/backup/restore-test', ['current_password' => Scenario::PASSWORD])->assertStatus(202);
    unlink($this->bridge.'/requests/pedido.json'); // o servidor atendeu e removeu o pedido

    $this->b->post('/api/v1/platform/backup/run', ['current_password' => Scenario::PASSWORD])->assertStatus(429);

    bridgeFile($this, 'last-request.json', ['at' => now()->subMinutes(11)->utc()->toIso8601String()]);
    $this->b->post('/api/v1/platform/backup/run', ['current_password' => Scenario::PASSWORD])->assertStatus(202);
    expect(AuditLog::query()->whereIn('event', [AuditEvent::BACKUP_REQUESTED, AuditEvent::BACKUP_RESTORE_TEST_REQUESTED])->count())->toBe(2);
});

it('enquanto o servidor executa, não aceita novo pedido; pedido sem resposta é sinalizado', function () {
    bridgeFile($this, 'status.json', ['updated_at' => now()->utc()->toIso8601String(), 'running' => ['action' => 'run', 'started_at' => now()->utc()->toIso8601String()]]);
    $this->b->get('/api/v1/platform/backup')->assertJsonPath('data.running', 'run');
    $this->b->post('/api/v1/platform/backup/run', ['current_password' => Scenario::PASSWORD])->assertStatus(409);

    unlink($this->bridge.'/status.json');
    bridgeFile($this, 'requests/pedido.json', ['action' => 'run', 'requested_at' => now()->subMinutes(30)->utc()->toIso8601String()]);
    $this->b->get('/api/v1/platform/backup')->assertJsonPath('data.pending.unanswered', true);
});
