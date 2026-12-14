<?php

use App\Models\UserProjectAccess;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Dashboard avançado: plano, semáforos, período anterior, caixa previsto, permissões e isolamento. Dados "DEMO". */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->supplier = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Fornecedor'])->assertCreated()->json('data.uuid');
});

function advancedProject(object $t, string $name, ?string $expectedEnd = null): string
{
    $uuid = $t->b->post('/api/v1/projects', ['company_uuid' => $t->co, 'name' => $name, 'start_date' => '2026-03-02', 'expected_end_date' => $expectedEnd])
        ->assertCreated()->json('data.uuid');
    $t->b->post("/api/v1/projects/{$uuid}/status", ['status' => 'in_progress'])->assertOk();

    return $uuid;
}

function advancedPayable(object $t, string $amount, string $issued, string $due, ?string $project = null): void
{
    $t->b->post('/api/v1/finance/payables', ['company_uuid' => $t->co, 'supplier_uuid' => $t->supplier, 'project_uuid' => $project, 'description' => 'DEMO Conta',
        'issue_date' => $issued, 'due_date' => $due, 'amount' => $amount])->assertCreated();
}

it('só o plano Start fica sem o dashboard avançado', function (?string $plan, bool $available) {
    $this->A->forceFill(['plan' => $plan])->save();

    $this->b->get('/api/v1/overview/advanced')->assertOk()->assertJsonPath('data.available', $available);
})->with([
    'sem plano' => [null, true],
    'start' => ['start', false],
    'pro' => ['pro', true],
    'business' => ['business', true],
    'enterprise' => ['enterprise', true],
]);

it('compara o planejado com o realizado e acende o semáforo de prazo', function () {
    $behind = advancedProject($this, 'DEMO Atrás', '2027-06-30');
    advancedProject($this, 'DEMO Vencida', '2026-11-30');
    $schedule = "/api/v1/projects/{$behind}/schedule";
    $this->b->post($schedule, ['origin' => 'blank'])->assertCreated();
    // terminou em novembro e nada foi executado: planejado 100%, realizado 0%
    $this->b->post("{$schedule}/tasks", ['name' => 'DEMO Contrapiso', 'planned_start' => '2026-11-02', 'duration_days' => 3])->assertCreated();

    $board = collect($this->b->get('/api/v1/overview/advanced')->assertOk()->json('data.projects'))->keyBy('name');

    expect($board['DEMO Atrás']['planned_percent'])->toEqual(100)
        ->and($board['DEMO Atrás']['physical_percent'])->toEqual(0)
        ->and($board['DEMO Atrás']['deadline'])->toBe('danger')
        ->and($board['DEMO Atrás']['cost'])->toBeNull()
        ->and($board['DEMO Vencida']['planned_percent'])->toBeNull()
        ->and($board['DEMO Vencida']['deadline'])->toBe('danger');
});

it('projeta o caixa em 30, 60 e 90 dias e separa o vencido', function () {
    advancedPayable($this, '100.00', '2026-11-01', '2026-11-20'); // vencida
    advancedPayable($this, '200.00', '2026-12-01', '2026-12-20');
    advancedPayable($this, '300.00', '2026-12-01', '2027-02-10');

    $forecast = $this->b->get('/api/v1/overview/advanced')->assertOk()->json('data.forecast');

    expect($forecast['overdue_out'])->toBe('100.00')
        ->and(array_column($forecast['periods'], 'out'))->toBe(['200.00', '200.00', '500.00'])
        ->and(array_column($forecast['periods'], 'projected'))->toBe(['-200.00', '-200.00', '-500.00']);
});

it('soma os custos do período e filtra por obra', function () {
    $project = advancedProject($this, 'DEMO Obra');
    advancedPayable($this, '150.00', '2026-11-10', '2026-12-10', $project);
    advancedPayable($this, '50.00', '2026-11-12', '2026-12-10');
    advancedPayable($this, '999.00', '2026-01-15', '2026-12-10'); // fora do período

    $this->b->get('/api/v1/overview/advanced?from=2026-11-01&to=2026-11-30')->assertOk()
        ->assertJsonPath('data.costs.total', '200.00')
        ->assertJsonPath('data.costs.suppliers', [['name' => 'DEMO Fornecedor', 'value' => '200.00']])
        ->assertJsonPath('data.costs.by_project', [['name' => 'DEMO Obra', 'value' => '150.00'], ['name' => 'Sem obra', 'value' => '50.00']])
        ->assertJsonPath('data.previous', ['from' => '2026-10-02', 'to' => '2026-10-31']);

    $this->b->get("/api/v1/overview/advanced?from=2026-11-01&to=2026-11-30&project_uuid={$project}")->assertOk()
        ->assertJsonPath('data.costs.total', '150.00')
        ->assertJsonPath('data.forecast.balance', null);
});

it('monta a curva S com o custo previsto do cronograma e o custo lançado', function () {
    $project = advancedProject($this, 'DEMO Obra');
    $budget = $this->b->post('/api/v1/budgets', ['company_uuid' => $this->co, 'project_uuid' => $project, 'code' => 'ORC-1', 'title' => 'DEMO', 'mode' => 'manual'])
        ->assertCreated()->json('data.uuid');
    $version = "/api/v1/budgets/{$budget}/versions/1";
    $group = $this->b->post("{$version}/groups", ['code' => '1', 'name' => 'DEMO Etapa'])->assertCreated()->json('data.id');
    $this->b->post("{$version}/items", ['group_id' => $group, 'code' => '1.1', 'description' => 'DEMO Item', 'unit_code' => 'VB', 'quantity' => '1', 'unit_cost' => '1000'])->assertCreated();
    $this->b->post("/api/v1/budgets/{$budget}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/budgets/{$budget}/workflow/approve")->assertOk();
    $this->b->post("/api/v1/projects/{$project}/schedule", ['origin' => 'budget', 'budget_uuid' => $budget, 'version' => 1])->assertCreated();
    advancedPayable($this, '250.00', '2026-11-10', '2026-12-10', $project);

    $data = $this->b->get('/api/v1/overview/advanced')->assertOk()->json('data');
    $last = $data['curve'][count($data['curve']) - 1];
    $current = collect($data['curve'])->whereNotNull('actual')->last();

    expect($last['planned'])->toBe('1000.00')
        ->and($current['actual'])->toBe('250.00')
        ->and($data['projects'][0]['actual'])->toBe('250.00')
        ->and($data['projects'][0]['financial_percent'])->toEqual(25)
        ->and($data['projects'][0]['cost'])->toBe('danger');
});

it('cada bloco exige a própria permissão e não mostra obra sem acesso', function () {
    $mine = advancedProject($this, 'DEMO Liberada');
    $other = advancedProject($this, 'DEMO Outra');
    Concerns::role($this->A, 'demo-advanced', ['projects.view']);
    $user = Scenario::member($this->A, 'demo-advanced');
    app(TenantContext::class)->run($this->A, function () use ($user, $mine): void {
        (new UserProjectAccess)->forceFill(['user_id' => $user->id, 'access_level' => 'view', 'granted_by' => $this->admin->id,
            'project_id' => DB::table('projects')->where('uuid', $mine)->value('id')])->save();
    });
    $browser = new Browser($this);
    $browser->login($user->email)->assertOk();

    $browser->get('/api/v1/overview/advanced')->assertOk()
        ->assertJsonCount(1, 'data.projects')
        ->assertJsonPath('data.projects.0.uuid', $mine)
        ->assertJsonPath('data.curve', null)
        ->assertJsonPath('data.forecast', null)
        ->assertJsonPath('data.costs', null)
        ->assertJsonPath('data.orders', null)
        ->assertJsonPath('data.stock', null)
        ->assertJsonPath('data.labor', null);
    $browser->get("/api/v1/overview/advanced?project_uuid={$other}")->assertNotFound();
});

it('não mistura organizações, valida o período e exige sessão', function () {
    $project = advancedProject($this, 'DEMO da organização A');
    $this->b->get('/api/v1/overview/advanced?from=2026-12-01&to=2026-11-01')->assertUnprocessable();

    $browser = new Browser($this);
    $browser->login(Scenario::member(Scenario::tenant(), 'admin')->email)->assertOk();
    $browser->get('/api/v1/overview/advanced')->assertOk()->assertJsonPath('data.projects', []);
    $browser->get("/api/v1/overview/advanced?project_uuid={$project}")->assertNotFound();

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/overview/advanced')->assertUnauthorized();
});
