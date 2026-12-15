<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\ProjectStatusHistory;
use App\Modules\Audit\AuditEvent;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Fase 3 — etapa 5: API de obras. Acesso por obra (D-P24), status com histórico (D-P27), equipe, fases,
 * endereço, vínculo de documentos (D-P19), isolamento e auditoria. Dados "DEMO".
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->B = Scenario::tenant();
    $this->adminA = Scenario::member($this->A, 'admin');
    $this->memberA = Scenario::member($this->A, 'member');
    $this->b = new Browser($this);
    $this->b->login($this->adminA->email)->assertOk();
    $this->mb = new Browser($this);
    $this->mb->login($this->memberA->email)->assertOk();

    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->co2 = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra', 'document_number' => '11444777000161'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'DEMO-OBRA-1', 'name' => 'DEMO Residencial'])
        ->assertCreated()->json('data.uuid');
});

function grantTo(object $t, $user, string $level, ?string $obra = null): void
{
    $t->b->post('/api/v1/projects/'.($obra ?? $t->obra).'/access', ['user_uuid' => $user->uuid, 'access_level' => $level])->assertOk();
}

// ---------------------------------------------------------------- CRUD e validações
it('admin cria, lista, mostra, edita e exclui obra; status nasce planning e não é editável pelo PUT', function () {
    $cli = $this->b->post('/api/v1/customers', ['company_uuid' => $this->co, 'type' => 'person', 'name' => 'DEMO Cliente'])->json('data.uuid');
    $resp = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Engenheira'])->json('data.uuid');

    $this->b->put("/api/v1/projects/{$this->obra}", ['customer_uuid' => $cli, 'technical_manager_uuid' => $resp, 'contract_value' => '150000.50',
        'start_date' => '2026-02-01', 'expected_end_date' => '2026-12-20', 'progress' => 10])
        ->assertOk()->assertJsonPath('data.customer.uuid', $cli)->assertJsonPath('data.technical_manager.uuid', $resp)
        ->assertJsonPath('data.contract_value', '150000.50')->assertJsonPath('data.status', 'planning')->assertJsonPath('data.access_level', 'manage');
    $this->b->put("/api/v1/projects/{$this->obra}", ['status' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('status', 'error.details');

    $this->b->get('/api/v1/projects?q=DEMO-OBRA')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.access_level', 'manage');
    $this->b->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonPath('data.code', 'DEMO-OBRA-1')
        ->assertJsonMissingPath('data.id')->assertJsonMissingPath('data.tenant_id');
    $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'DEMO-OBRA-1', 'name' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('code', 'error.details');
    $this->b->delete("/api/v1/projects/{$this->obra}")->assertNoContent();
    $this->b->get("/api/v1/projects/{$this->obra}")->assertNotFound();
});

it('cliente e responsável técnico precisam ser da mesma empresa da obra; datas coerentes', function () {
    $cliOutra = $this->b->post('/api/v1/customers', ['company_uuid' => $this->co2, 'type' => 'person', 'name' => 'DEMO'])->json('data.uuid');
    $engOutra = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co2, 'name' => 'DEMO'])->json('data.uuid');

    $this->b->put("/api/v1/projects/{$this->obra}", ['customer_uuid' => $cliOutra])->assertUnprocessable()->assertJsonValidationErrors('customer_uuid', 'error.details');
    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $engOutra])->assertUnprocessable()->assertJsonValidationErrors('technical_manager_uuid', 'error.details');
    $this->b->put("/api/v1/projects/{$this->obra}", ['start_date' => '2026-05-01', 'expected_end_date' => '2026-04-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('expected_end_date', 'error.details');
    $this->b->put("/api/v1/projects/{$this->obra}", ['progress' => 101])->assertUnprocessable();
    // edição parcial: mover só o início para depois do fim já gravado → 422 (CHECK do banco convertido), nunca 500
    $this->b->put("/api/v1/projects/{$this->obra}", ['start_date' => '2026-01-01', 'expected_end_date' => '2026-03-01'])->assertOk();
    $this->b->put("/api/v1/projects/{$this->obra}", ['expected_end_date' => '2025-12-01'])->assertUnprocessable()->assertJsonValidationErrors('expected_end_date', 'error.details');
    $this->b->put("/api/v1/projects/{$this->obra}", ['start_date' => '2026-06-01'])->assertUnprocessable()->assertJsonPath('error.code', 'constraint_violation');
});

// ---------------------------------------------------------------- acesso por obra (D-P24)
it('member só vê obras liberadas; o nível limita a ação; sem acesso = 404', function () {
    $outra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'DEMO-OBRA-2', 'name' => 'DEMO 2'])->json('data.uuid');

    $this->mb->get('/api/v1/projects')->assertOk()->assertJsonPath('meta.total', 0);
    $this->mb->get("/api/v1/projects/{$this->obra}")->assertNotFound();
    $this->mb->post('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'X', 'name' => 'x'])->assertForbidden();

    grantTo($this, $this->memberA, 'view');
    $this->mb->get('/api/v1/projects')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.access_level', 'view');
    $this->mb->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonPath('data.access_level', 'view');
    $this->mb->put("/api/v1/projects/{$this->obra}", ['name' => 'x'])->assertForbidden();
    $this->mb->get("/api/v1/projects/{$outra}")->assertNotFound();

    grantTo($this, $this->memberA, 'edit');
    $this->mb->put("/api/v1/projects/{$this->obra}", ['name' => 'DEMO Renomeada'])->assertOk();
    $this->mb->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'DEMO Fundação'])->assertCreated();
    $this->mb->get("/api/v1/projects/{$this->obra}/access")->assertForbidden();
    $this->mb->delete("/api/v1/projects/{$this->obra}")->assertForbidden(); // excluir exige projects.manage

    grantTo($this, $this->memberA, 'manage');
    $this->mb->get("/api/v1/projects/{$this->obra}/access")->assertOk()->assertJsonPath('data.0.access_level', 'manage');
});

it('acesso: só membro ativo do tenant; concessão, alteração e revogação auditadas', function () {
    $estranho = Scenario::member($this->B, 'admin');
    $this->b->post("/api/v1/projects/{$this->obra}/access", ['user_uuid' => $estranho->uuid, 'access_level' => 'view'])
        ->assertUnprocessable()->assertJsonValidationErrors('user_uuid', 'error.details');
    $this->b->post("/api/v1/projects/{$this->obra}/access", ['user_uuid' => $this->memberA->uuid, 'access_level' => 'owner'])->assertUnprocessable();

    grantTo($this, $this->memberA, 'view');
    grantTo($this, $this->memberA, 'view'); // idempotente: sem novo evento
    grantTo($this, $this->memberA, 'edit');
    $this->b->delete("/api/v1/projects/{$this->obra}/access/{$this->memberA->uuid}")->assertNoContent();
    $this->b->delete("/api/v1/projects/{$this->obra}/access/{$this->memberA->uuid}")->assertNotFound();
    $this->mb->get("/api/v1/projects/{$this->obra}")->assertNotFound();

    $logs = AuditLog::query()->whereIn('event', [AuditEvent::PROJECT_ACCESS_GRANTED, AuditEvent::PROJECT_ACCESS_REVOKED])->orderBy('id')->get();
    expect($logs->pluck('event')->all())->toBe([AuditEvent::PROJECT_ACCESS_GRANTED, AuditEvent::PROJECT_ACCESS_GRANTED, AuditEvent::PROJECT_ACCESS_REVOKED])
        ->and($logs[1]->old_values)->toEqual(['user_id' => $this->memberA->id, 'access_level' => 'view', 'function' => null])
        ->and($logs[1]->new_values)->toEqual(['user_id' => $this->memberA->id, 'access_level' => 'edit', 'function' => null, 'automatic' => false])
        ->and($logs->pluck('tenant_id')->unique()->all())->toBe([$this->A->id]);
});

// ---------------------------------------------------------------- status (D-P27)
it('reabrir obra concluída: só administrador, com motivo; apaga o término real', function () {
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertOk();
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'completed'])->assertOk();

    grantTo($this, $this->memberA, 'edit');
    $this->mb->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress', 'reason' => 'Foi engano'])->assertForbidden();

    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'paused', 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_transition');
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress', 'reason' => 'Concluída por engano'])
        ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.actual_end_date', null);
});

it('concluir a obra grava progresso 100% e término real (hoje, ou o já informado)', function () {
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertOk();
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'completed'])->assertOk()
        ->assertJsonPath('data.progress', 100)->assertJsonPath('data.actual_end_date', now()->toDateString());

    $outra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Término informado', 'start_date' => '2026-01-10'])->json('data.uuid');
    $this->b->post("/api/v1/projects/{$outra}/status", ['status' => 'in_progress'])->assertOk();
    $this->b->put("/api/v1/projects/{$outra}", ['actual_end_date' => '2026-03-15'])->assertOk();
    $this->b->post("/api/v1/projects/{$outra}/status", ['status' => 'completed'])->assertOk()
        ->assertJsonPath('data.progress', 100)->assertJsonPath('data.actual_end_date', '2026-03-15');
});

it('status: só transições permitidas; histórico append-only e auditoria com motivo', function () {
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'completed'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_transition');
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress', 'reason' => 'DEMO início'])
        ->assertOk()->assertJsonPath('data.status', 'in_progress');
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'paused'])->assertOk();

    $this->b->get("/api/v1/projects/{$this->obra}/status-history")->assertOk()
        ->assertJsonPath('data.0.to_status', 'paused')->assertJsonPath('data.1.from_status', 'planning')
        ->assertJsonPath('data.1.reason', 'DEMO início')->assertJsonPath('data.1.changed_by.uuid', $this->adminA->uuid);

    $log = AuditLog::query()->where('event', AuditEvent::PROJECT_STATUS_CHANGED)->orderBy('id')->first();
    expect($log->old_values)->toBe(['status' => 'planning'])->and($log->new_values)->toBe(['status' => 'in_progress'])
        ->and($log->metadata['reason'])->toBe('DEMO início')
        ->and(app(TenantContext::class)->run($this->A, fn () => ProjectStatusHistory::query()->count()))->toBe(2);

    grantTo($this, $this->memberA, 'view');
    $this->mb->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertForbidden();
});

// ---------------------------------------------------------------- fases, equipe e endereço
it('fases: até 3 níveis, pai da mesma obra, exclusão de fase com filhas bloqueada', function () {
    $outra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'DEMO-OBRA-2', 'name' => 'DEMO 2'])->json('data.uuid');
    $n1 = $this->b->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'DEMO 1'])->assertCreated()->json('data.id');
    $n2 = $this->b->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'DEMO 1.1', 'parent_id' => $n1])->json('data.id');
    $n3 = $this->b->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'DEMO 1.1.1', 'parent_id' => $n2])->json('data.id');

    $this->b->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'x', 'parent_id' => $n3])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    $this->b->post("/api/v1/projects/{$outra}/phases", ['name' => 'x', 'parent_id' => $n1])->assertUnprocessable()->assertJsonValidationErrors('parent_id', 'error.details');
    $this->b->put("/api/v1/projects/{$outra}/phases/{$n1}", ['name' => 'x'])->assertNotFound();
    $this->b->delete("/api/v1/projects/{$this->obra}/phases/{$n1}")->assertStatus(409)->assertJsonPath('error.code', 'in_use');
    $this->b->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonCount(3, 'data.phases');
});

it('equipe: funcionário da mesma empresa, um vínculo em aberto; funcionário na equipe não pode ser excluído', function () {
    $func = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Mestre'])->json('data.uuid');
    $deFora = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co2, 'name' => 'DEMO Fora'])->json('data.uuid');

    $id = $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $func, 'role' => 'Mestre de obras', 'started_on' => '2026-02-01'])
        ->assertCreated()->assertJsonPath('data.employee.uuid', $func)->json('data.id');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $func, 'started_on' => '2026-03-01'])->assertStatus(409)->assertJsonPath('error.code', 'duplicate');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $deFora, 'started_on' => '2026-03-01'])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    $this->b->delete("/api/v1/employees/{$func}")->assertStatus(409)->assertJsonPath('error.code', 'employee_in_use');

    $this->b->put("/api/v1/projects/{$this->obra}/members/{$id}", ['ended_on' => '2026-01-01'])->assertUnprocessable();
    $this->b->put("/api/v1/projects/{$this->obra}/members/{$id}", ['ended_on' => '2026-04-30'])->assertOk()->assertJsonPath('data.ended_on', '2026-04-30');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $func, 'started_on' => '2026-05-01'])->assertCreated();
    $this->b->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonCount(2, 'data.members')
        ->assertJsonMissingPath('data.members.0.employee.document_number');
});

it('endereço da obra: tipo padrão "site", um único principal', function () {
    $this->b->post("/api/v1/projects/{$this->obra}/addresses", ['street' => 'Rua DEMO', 'city' => 'Cuiabá', 'state' => 'MT'])
        ->assertCreated()->assertJsonPath('data.kind', 'site');
    $this->b->post("/api/v1/projects/{$this->obra}/addresses", ['kind' => 'main', 'street' => 'Rua DEMO', 'city' => 'Cuiabá', 'state' => 'MT'])->assertCreated();
    $this->b->post("/api/v1/projects/{$this->obra}/addresses", ['kind' => 'main', 'street' => 'Rua 2', 'city' => 'Cuiabá', 'state' => 'MT'])
        ->assertStatus(409)->assertJsonPath('error.code', 'main_address_exists');
    $this->b->get("/api/v1/projects/{$this->obra}/addresses")->assertOk()->assertJsonCount(2, 'data');
});

// ---------------------------------------------------------------- documentos (D-P19)
it('documento vinculado a obra, funcionário e equipamento; vincular à obra exige nível edit; filtro respeita o acesso', function () {
    $func = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO'])->json('data.uuid');
    $eq = $this->b->post('/api/v1/equipment', ['company_uuid' => $this->co, 'name' => 'DEMO'])->json('data.uuid');
    $doc = $this->b->post('/api/v1/documents', ['title' => 'DEMO Alvará'])->json('data.uuid');

    foreach (['project' => $this->obra, 'employee' => $func, 'equipment' => $eq] as $type => $key) {
        $this->b->post("/api/v1/documents/{$doc}/links", ['linkable_type' => $type, 'linkable_key' => $key])->assertCreated()->assertJsonPath('data.linkable_type', $type);
    }
    $this->b->get("/api/v1/documents?linkable_type=project&linkable_key={$this->obra}")->assertOk()->assertJsonPath('meta.total', 1);

    // member com documents.view mas sem acesso à obra: o filtro não revela nada; vincular → 404
    $this->mb->get("/api/v1/documents?linkable_type=project&linkable_key={$this->obra}")->assertOk()->assertJsonPath('meta.total', 0);
    grantTo($this, $this->memberA, 'view');
    $this->mb->get("/api/v1/documents?linkable_type=project&linkable_key={$this->obra}")->assertOk()->assertJsonPath('meta.total', 1);
    // member não tem employees.view: filtro por funcionário não revela
    $this->mb->get("/api/v1/documents?linkable_type=employee&linkable_key={$func}")->assertOk()->assertJsonPath('meta.total', 0);
});

// ---------------------------------------------------------------- isolamento, token e auditoria
it('obra de outro tenant responde 404 em todas as rotas de detalhe, mesmo para admin', function () {
    $bb = new Browser($this);
    $bb->login(Scenario::member($this->B, 'admin')->email)->assertOk();

    $bb->get("/api/v1/projects/{$this->obra}")->assertNotFound();
    $bb->put("/api/v1/projects/{$this->obra}", ['name' => 'x'])->assertNotFound();
    $bb->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertNotFound();
    $bb->post("/api/v1/projects/{$this->obra}/phases", ['name' => 'x'])->assertNotFound();
    $bb->get("/api/v1/projects/{$this->obra}/access")->assertNotFound();
    $bb->get('/api/v1/projects')->assertOk()->assertJsonPath('meta.total', 0);
    $coB = app(TenantContext::class)->run($this->B, fn () => Company::create(['legal_name' => 'DEMO B', 'document_number' => '11222333000181']));
    $this->b->post('/api/v1/projects', ['company_uuid' => $coB->uuid, 'code' => 'X', 'name' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('company_uuid', 'error.details');
});

it('token: projects.view não cria; sem manage no token, vale o acesso por obra (D-29 × D-P24)', function () {
    $token = $this->b->post('/api/v1/tokens', ['name' => 'bi', 'expires_in_days' => 30, 'abilities' => ['projects.view']])->assertCreated()->json('token');

    // sem projects.manage no token, até o admin passa a depender do acesso por obra (interseção D-29 × D-P24)
    $this->withToken($token)->getJson('/api/v1/projects')->assertOk()->assertJsonPath('meta.total', 0);
    $this->withToken($token)->getJson("/api/v1/projects/{$this->obra}")->assertNotFound();
    $this->withToken($token)->postJson('/api/v1/projects', ['company_uuid' => $this->co, 'code' => 'X', 'name' => 'x'])->assertForbidden();

    grantTo($this, $this->adminA, 'edit');
    $this->withToken($token)->getJson("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonPath('data.access_level', 'edit');
    $this->withToken($token)->postJson("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertOk();
});

it('todos os eventos próprios da Fase 3 são emitidos por operações reais e ficam no tenant', function () {
    grantTo($this, $this->memberA, 'view');
    $this->b->delete("/api/v1/projects/{$this->obra}/access/{$this->memberA->uuid}")->assertNoContent();
    $this->b->post("/api/v1/projects/{$this->obra}/status", ['status' => 'in_progress'])->assertOk();

    $emitidos = AuditLog::query()->distinct()->pluck('event')->all();
    expect(array_values(array_diff(AuditEvent::phase3(), $emitidos)))->toBe([])
        ->and(AuditLog::query()->whereIn('event', AuditEvent::phase3())->pluck('tenant_id')->unique()->all())->toBe([$this->A->id]);
});

// ---------------------------------------------------------------- código automático OB-NNN/AAAA
it('código vazio gera OB-NNN/AAAA com o ano da data de início; numeração recomeça por ano; manual é respeitado', function () {
    $novo = fn (array $x) => $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO', ...$x])->assertCreated()->json('data.code');

    expect($novo(['start_date' => '2026-03-01']))->toBe('OB-001/2026')
        ->and($novo(['start_date' => '2026-07-10', 'code' => '']))->toBe('OB-002/2026')
        ->and($novo(['start_date' => '2027-01-05']))->toBe('OB-001/2027') // outro ano: recomeça
        ->and($novo(['code' => 'ESPECIAL-9']))->toBe('ESPECIAL-9');        // digitado: mantido

    $this->b->get('/api/v1/projects/next-code?start_date=2026-12-31')->assertOk()->assertJsonPath('data.code', 'OB-003/2026')->assertJsonPath('data.year', 2026);
    $this->b->get('/api/v1/projects/next-code')->assertOk()->assertJsonPath('data.year', (int) now()->format('Y'));

    // código de obra excluída não é reaproveitado
    $uuid = collect($this->b->get('/api/v1/projects?q=OB-002')->json('data'))->first()['uuid'];
    $this->b->delete("/api/v1/projects/{$uuid}")->assertNoContent();
    expect($novo(['start_date' => '2026-08-01']))->toBe('OB-003/2026');

    // sequência é por tenant
    $bb = new Browser($this);
    $bb->login(Scenario::member($this->B, 'admin')->email)->assertOk();
    $coB = $bb->post('/api/v1/companies', ['legal_name' => 'DEMO B', 'document_number' => '11222333000181'])->json('data.uuid');
    expect($bb->post('/api/v1/projects', ['company_uuid' => $coB, 'name' => 'DEMO', 'start_date' => '2026-01-01'])->assertCreated()->json('data.code'))->toBe('OB-001/2026');

    // member (sem projects.manage) não consulta a sugestão
    $this->mb->get('/api/v1/projects/next-code')->assertForbidden();
});

it('regressão: busca com 3+ dígitos em obras e documentos não quebra (tabelas sem CPF/CNPJ)', function () {
    $this->b->get('/api/v1/projects?q=OB-001')->assertOk();
    $this->b->get('/api/v1/projects?q=2026')->assertOk();
    $this->b->post('/api/v1/documents', ['title' => 'DEMO Alvará 2026'])->assertCreated();
    $this->b->get('/api/v1/documents?q=2026')->assertOk()->assertJsonPath('meta.total', 1);
});

it('painel de obras (A-46): encarregado da mesma empresa, filtros por situação/responsável/encarregado, efetivos e dias decorridos', function () {
    $eng = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Engenheira'])->json('data.uuid');
    $enc = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Encarregado'])->json('data.uuid');
    $fora = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co2, 'name' => 'DEMO Fora'])->json('data.uuid');

    $this->b->put("/api/v1/projects/{$this->obra}", ['foreman_uuid' => $fora])->assertUnprocessable()->assertJsonValidationErrors('foreman_uuid', 'error.details');
    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $eng, 'foreman_uuid' => $enc, 'start_date' => now()->subDays(10)->toDateString()])
        ->assertOk()->assertJsonPath('data.foreman.uuid', $enc)->assertJsonPath('data.elapsed_days', 10);

    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $enc, 'started_on' => now()->subDays(5)->toDateString()])->assertCreated();
    $saiu = $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $eng, 'started_on' => now()->subDays(9)->toDateString()])->json('data.id');
    $this->b->put("/api/v1/projects/{$this->obra}/members/{$saiu}", ['ended_on' => now()->subDay()->toDateString()])->assertOk();

    $outra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Concluída'])->json('data.uuid');
    $this->b->post("/api/v1/projects/{$outra}/status", ['status' => 'in_progress'])->assertOk();
    $this->b->post("/api/v1/projects/{$outra}/status", ['status' => 'completed'])->assertOk();

    $this->b->get('/api/v1/projects?situation=active')->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.uuid', $this->obra)->assertJsonPath('data.0.active_members', 1)->assertJsonPath('data.0.technical_manager.uuid', $eng);
    $this->b->get('/api/v1/projects?situation=inactive')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.uuid', $outra);
    $this->b->get("/api/v1/projects?foreman_uuid={$enc}")->assertOk()->assertJsonPath('meta.total', 1);
    $this->b->get("/api/v1/projects?technical_manager_uuid={$enc}")->assertOk()->assertJsonPath('meta.total', 0);
    $this->b->get("/api/v1/projects/{$outra}")->assertOk()->assertJsonPath('data.elapsed_days', 0)->assertJsonPath('data.active_members', 0); // sem data de início
    $this->b->delete("/api/v1/employees/{$enc}")->assertStatus(409); // encarregado em uso
});

it('dados técnicos e endereço do canteiro no formulário (A-47): CNO, área, prazo calcula a entrega, coordenadas preservadas', function () {
    $this->b->put("/api/v1/projects/{$this->obra}", ['cno' => '12.345.67890/1'])->assertUnprocessable()->assertJsonValidationErrors('cno', 'error.details'); // 11 dígitos
    $this->b->put("/api/v1/projects/{$this->obra}", ['built_area' => '0'])->assertUnprocessable();
    $this->b->put("/api/v1/projects/{$this->obra}", ['cno' => '12.345.67890/12', 'built_area' => '180.50', 'start_date' => '2026-01-31', 'duration_months' => 1])
        ->assertOk()->assertJsonPath('data.cno', '123456789012')->assertJsonPath('data.built_area', '180.50')
        ->assertJsonPath('data.duration_months', 1)->assertJsonPath('data.expected_end_date', '2026-02-28'); // sem transbordar o mês
    $this->b->put("/api/v1/projects/{$this->obra}", ['duration_months' => 3, 'expected_end_date' => '2026-12-31'])->assertOk()
        ->assertJsonPath('data.expected_end_date', '2026-12-31'); // entrega informada prevalece

    $this->b->put("/api/v1/projects/{$this->obra}", ['site_address' => ['street' => 'Rua DEMO']])->assertUnprocessable()
        ->assertJsonValidationErrors(['site_address.city', 'site_address.state'], 'error.details');
    $addr = ['postal_code' => '78068-727', 'street' => 'Rua DEMO', 'number' => '10', 'district' => 'Centro DEMO', 'city' => 'Cuiabá', 'state' => 'MT'];
    $this->b->put("/api/v1/projects/{$this->obra}", ['site_address' => $addr])->assertOk()
        ->assertJsonPath('data.site_address.postal_code', '78068727')->assertJsonPath('data.site_address.kind', 'site');
    $id = $this->b->get("/api/v1/projects/{$this->obra}")->json('data.site_address.id');
    $this->b->put("/api/v1/projects/{$this->obra}/addresses/{$id}", ['latitude' => '-15.6', 'longitude' => '-56.1'])->assertOk();

    $this->b->put("/api/v1/projects/{$this->obra}", ['name' => 'DEMO Renomeada', 'site_address' => $addr])->assertOk()
        ->assertJsonPath('data.site_address.latitude', '-15.6000000'); // endereço igual: mantém o pino
    $this->b->put("/api/v1/projects/{$this->obra}", ['site_address' => ['number' => '20'] + $addr])->assertOk()
        ->assertJsonPath('data.site_address.number', '20')->assertJsonPath('data.site_address.latitude', null); // mudou: localizar de novo
    expect($this->b->get("/api/v1/projects/{$this->obra}")->json('data.addresses'))->toHaveCount(1); // atualiza, não duplica

    $nova = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Com endereço', 'site_address' => $addr])->assertCreated()->json('data.uuid');
    $this->b->get('/api/v1/projects?per_page=50')->assertOk()->assertJsonPath('data.0.site_address.city', 'Cuiabá');
    $this->b->get("/api/v1/projects/{$nova}")->assertJsonPath('data.site_address.street', 'Rua DEMO');
});

it('encargo social da obra (A-47, D-P03): orçamento manual herda; base SINAPI com outro regime é recusada', function () {
    $this->b->put("/api/v1/projects/{$this->obra}", ['social_charges_regime' => 'x'])->assertUnprocessable();
    $this->b->put("/api/v1/projects/{$this->obra}", ['social_charges_regime' => 'with_relief'])->assertOk()->assertJsonPath('data.social_charges_regime', 'with_relief');

    $this->b->post('/api/v1/budgets', ['company_uuid' => $this->co, 'project_uuid' => $this->obra, 'title' => 'DEMO', 'mode' => 'manual'])
        ->assertCreated()->assertJsonPath('data.social_charges_regime', 'with_relief');

    $src = DB::table('reference_sources')->insertGetId(['code' => 'SINAPI', 'name' => 'SINAPI']);
    $nao = DB::table('reference_datasets')->insertGetId(['source_id' => $src, 'version' => '2024-12', 'state' => 'MT', 'charges_regime' => 'without_relief', 'status' => 'active']);
    $des = DB::table('reference_datasets')->insertGetId(['source_id' => $src, 'version' => '2024-12', 'state' => 'MT', 'charges_regime' => 'with_relief', 'status' => 'active']);
    $ref = ['company_uuid' => $this->co, 'project_uuid' => $this->obra, 'title' => 'DEMO', 'mode' => 'reference'];
    $this->b->post('/api/v1/budgets', $ref + ['reference_dataset_id' => $nao])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    $this->b->post('/api/v1/budgets', $ref + ['reference_dataset_id' => $des])->assertCreated()->assertJsonPath('data.social_charges_regime', 'with_relief');
});

it('função na obra: concedida com o acesso, listada, limitada às funções existentes e auditada', function () {
    $url = "/api/v1/projects/{$this->obra}/access";
    $this->b->post($url, ['user_uuid' => $this->memberA->uuid, 'access_level' => 'edit', 'project_function' => 'storekeeper'])
        ->assertOk()->assertJsonPath('data.project_function', 'storekeeper');
    $this->b->get($url)->assertOk()->assertJsonPath('data.0.project_function', 'storekeeper')->assertJsonPath('data.0.is_automatic', false);
    $this->b->post($url, ['user_uuid' => $this->memberA->uuid, 'access_level' => 'edit', 'project_function' => 'chefe'])
        ->assertUnprocessable()->assertJsonValidationErrors('project_function', 'error.details');

    $log = AuditLog::query()->where('event', AuditEvent::PROJECT_ACCESS_GRANTED)->latest('id')->first();
    expect($log->new_values)->toEqual(['user_id' => $this->memberA->id, 'access_level' => 'edit', 'function' => 'storekeeper', 'automatic' => false]);
});

it('responsável técnico e encarregado ligados a um usuário ganham acesso sozinhos e o perdem ao deixarem a obra', function () {
    $eng = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Engenheira', 'user_uuid' => $this->memberA->uuid])->assertCreated()->json('data.uuid');
    $semUsuario = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Sem usuário'])->json('data.uuid');
    $url = "/api/v1/projects/{$this->obra}/access";

    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $eng, 'foreman_uuid' => $semUsuario])->assertOk();
    $this->b->get($url)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.user.uuid', $this->memberA->uuid)->assertJsonPath('data.0.access_level', 'edit')
        ->assertJsonPath('data.0.project_function', 'engineer')->assertJsonPath('data.0.is_automatic', true);
    $this->mb->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonPath('data.access_level', 'edit');

    // trocar o responsável retira o acesso automático
    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $semUsuario])->assertOk();
    $this->b->get($url)->assertJsonCount(0, 'data');
    $this->mb->get("/api/v1/projects/{$this->obra}")->assertNotFound();
});

it('acesso concedido à mão não é alterado nem removido pela troca de responsável', function () {
    $eng = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Engenheira', 'user_uuid' => $this->memberA->uuid])->json('data.uuid');
    $outro = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Outro'])->json('data.uuid');
    grantTo($this, $this->memberA, 'manage');

    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $eng])->assertOk();
    $this->b->get("/api/v1/projects/{$this->obra}/access")->assertJsonPath('data.0.access_level', 'manage')->assertJsonPath('data.0.is_automatic', false);
    $this->b->put("/api/v1/projects/{$this->obra}", ['technical_manager_uuid' => $outro])->assertOk();
    $this->b->get("/api/v1/projects/{$this->obra}/access")->assertJsonCount(1, 'data')->assertJsonPath('data.0.access_level', 'manage');
});
