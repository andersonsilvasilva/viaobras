<?php

use App\Models\UserProjectAccess;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Visão geral só com dados registrados: contagens, regra de atraso, permissões por bloco e isolamento. Dados "DEMO". */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
});

function overviewProject(object $t, string $name, ?string $status = null, ?string $expectedEnd = null): string
{
    $uuid = $t->b->post('/api/v1/projects', ['company_uuid' => $t->co, 'name' => $name, 'start_date' => '2026-03-02', 'expected_end_date' => $expectedEnd])
        ->assertCreated()->json('data.uuid');
    if ($status !== null) {
        $t->b->post("/api/v1/projects/{$uuid}/status", ['status' => $status])->assertOk();
    }

    return $uuid;
}

it('sem nada cadastrado devolve os blocos zerados', function () {
    $this->b->get('/api/v1/overview')->assertOk()
        ->assertJsonPath('data.date', '2026-12-03')
        ->assertJsonPath('data.projects.total', 0)
        ->assertJsonPath('data.projects.open', [])
        ->assertJsonPath('data.budgets.approved_value', '0.00')
        ->assertJsonPath('data.contracts.customer', ['active' => 0, 'value' => '0.00'])
        ->assertJsonPath('data.supplies.pending', 0)
        ->assertJsonPath('data.diaries.projects_without_today', 0)
        ->assertJsonPath('data.employees.active', 0);
});

it('conta obras, atrasos, atividades vencidas e obras sem o RDO de hoje', function () {
    $overdue = overviewProject($this, 'DEMO Atrasada', 'in_progress', '2026-11-30');
    overviewProject($this, 'DEMO Em dia', 'in_progress', '2027-06-30');
    overviewProject($this, 'DEMO Planejada');
    $schedule = "/api/v1/projects/{$overdue}/schedule";
    $this->b->post($schedule, ['origin' => 'blank'])->assertCreated();
    $this->b->post("{$schedule}/tasks", ['name' => 'DEMO Contrapiso', 'planned_start' => '2026-11-02', 'duration_days' => 3])->assertCreated();
    $this->b->post('/api/v1/diaries', ['project_uuid' => $overdue, 'date' => '2026-12-03'])->assertCreated();

    $this->b->get('/api/v1/overview')->assertOk()
        ->assertJsonPath('data.projects.total', 3)
        ->assertJsonPath('data.projects.in_progress', 2)
        ->assertJsonPath('data.projects.late', 1)
        ->assertJsonPath('data.projects.by_status', [['status' => 'planning', 'total' => 1], ['status' => 'in_progress', 'total' => 2]])
        ->assertJsonPath('data.projects.open.0.uuid', $overdue) // atrasadas primeiro
        ->assertJsonPath('data.projects.open.0.late', true)
        ->assertJsonPath('data.projects.open.0.late_tasks', 1)
        ->assertJsonPath('data.projects.open.1.late', false)
        ->assertJsonPath('data.schedule.late_tasks', 1)
        ->assertJsonPath('data.diaries.drafts', 1)
        ->assertJsonPath('data.diaries.projects_without_today', 1)
        ->assertJsonMissingPath('data.projects.open.0.id');
});

it('soma o preço final dos orçamentos aprovados e o valor dos contratos ativos por parte', function () {
    $project = overviewProject($this, 'DEMO Obra');
    $budget = $this->b->post('/api/v1/budgets', ['company_uuid' => $this->co, 'code' => 'ORC-1', 'title' => 'DEMO', 'mode' => 'manual'])->assertCreated()->json('data.uuid');
    $version = "/api/v1/budgets/{$budget}/versions/1";
    $group = $this->b->post("{$version}/groups", ['code' => '1', 'name' => 'DEMO Etapa'])->assertCreated()->json('data.id');
    $this->b->post("{$version}/items", ['group_id' => $group, 'code' => '1.1', 'description' => 'DEMO Item', 'unit_code' => 'VB', 'quantity' => '2', 'unit_cost' => '150.25'])->assertCreated();
    $this->b->post("/api/v1/budgets/{$budget}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/budgets/{$budget}/workflow/approve")->assertOk();

    $customer = $this->b->post('/api/v1/customers', ['company_uuid' => $this->co, 'type' => 'person', 'name' => 'DEMO Cliente'])->json('data.uuid');
    $contract = $this->b->post('/api/v1/contracts', ['project_uuid' => $project, 'kind' => 'customer', 'customer_uuid' => $customer,
        'object' => 'DEMO Execução', 'starts_at' => '2026-03-01'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/contracts/{$contract}/items", ['description' => 'DEMO Alvenaria', 'unit_code' => 'm²', 'quantity' => '10', 'unit_price' => '50.00'])->assertCreated();

    // contrato em rascunho não conta
    $this->b->get('/api/v1/overview')->assertJsonPath('data.contracts.customer', ['active' => 0, 'value' => '0.00']);
    $this->b->post("/api/v1/contracts/{$contract}/workflow/activate", ['signed_at' => '2026-02-20'])->assertOk();

    $this->b->get('/api/v1/overview')->assertOk()
        ->assertJsonPath('data.budgets.approved', 1)
        ->assertJsonPath('data.budgets.approved_value', '300.50')
        ->assertJsonPath('data.contracts.customer', ['active' => 1, 'value' => '500.00'])
        ->assertJsonPath('data.contracts.supplier', ['active' => 0, 'value' => '0.00']);
});

it('cada bloco exige a própria permissão e só conta as obras liberadas para a pessoa', function () {
    $mine = overviewProject($this, 'DEMO Liberada', 'in_progress');
    overviewProject($this, 'DEMO Outra', 'in_progress');
    Concerns::role($this->A, 'demo-overview', ['projects.view']);
    $user = Scenario::member($this->A, 'demo-overview');
    app(TenantContext::class)->run($this->A, function () use ($user, $mine): void {
        (new UserProjectAccess)->forceFill(['user_id' => $user->id, 'access_level' => 'view', 'granted_by' => $this->admin->id,
            'project_id' => DB::table('projects')->where('uuid', $mine)->value('id')])->save();
    });
    $browser = new Browser($this);
    $browser->login($user->email)->assertOk();

    $browser->get('/api/v1/overview')->assertOk()
        ->assertJsonPath('data.projects.total', 1)
        ->assertJsonPath('data.projects.open.0.uuid', $mine)
        ->assertJsonPath('data.projects.open.0.late_tasks', null)
        ->assertJsonPath('data.schedule', null)
        ->assertJsonPath('data.budgets', null)
        ->assertJsonPath('data.contracts', null)
        ->assertJsonPath('data.supplies', null)
        ->assertJsonPath('data.diaries', null);
});

it('não mistura organizações e exige sessão', function () {
    overviewProject($this, 'DEMO da organização A', 'in_progress');
    $other = Scenario::tenant();
    $browser = new Browser($this);
    $browser->login(Scenario::member($other, 'admin')->email)->assertOk();

    $browser->get('/api/v1/overview')->assertOk()->assertJsonPath('data.projects.total', 0)->assertJsonPath('data.diaries.projects_without_today', 0);

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/overview')->assertUnauthorized();
});

it('devolve as séries dos gráficos e listas com dados reais', function () {
    $overdue = overviewProject($this, 'DEMO Atrasada', 'in_progress', '2026-11-30');
    overviewProject($this, 'DEMO Planejada');
    $schedule = "/api/v1/projects/{$overdue}/schedule";
    $this->b->post($schedule, ['origin' => 'blank'])->assertCreated();
    $this->b->post("{$schedule}/tasks", ['name' => 'DEMO Contrapiso', 'planned_start' => '2026-11-02', 'duration_days' => 3])->assertCreated();

    $this->b->get('/api/v1/overview')->assertOk()
        ->assertJsonPath('data.charts.recent_projects.0.name', 'DEMO Planejada')
        ->assertJsonPath('data.charts.pending_tasks.0.name', 'DEMO Contrapiso')
        ->assertJsonPath('data.charts.pending_tasks.0.project.uuid', $overdue)
        ->assertJsonCount(6, 'data.charts.monthly_performance')
        ->assertJsonPath('data.charts.cost_distribution', [])
        ->assertJsonPath('data.charts.budget_vs_actual', [])
        ->assertJsonPath('data.charts.budget_totals', ['budget' => '0.00', 'actual' => '0.00'])
        ->assertJsonPath('data.finance.cash_flow', fn ($v) => is_array($v));
});
