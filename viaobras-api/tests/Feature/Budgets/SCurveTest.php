<?php

use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/* Curva S planejada do orçamento: custo distribuído pelas datas do cronograma gerado dele. Dados "DEMO". */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $this->orc = $this->b->post('/api/v1/budgets', ['company_uuid' => $co, 'project_uuid' => $this->obra, 'title' => 'DEMO', 'mode' => 'manual'])->json('data.uuid');
    $base = "/api/v1/budgets/{$this->orc}/versions/1";
    $g = $this->b->post("{$base}/groups", ['code' => '1', 'name' => 'DEMO Infra'])->json('data.id');
    $this->b->post("{$base}/items", ['group_id' => $g, 'code' => '1.1', 'description' => 'DEMO Estaca', 'unit_code' => 'm', 'quantity' => '120', 'unit_cost' => '80'])->assertCreated();
    $this->b->post("{$base}/items", ['group_id' => $g, 'code' => '1.2', 'description' => 'DEMO Baldrame', 'unit_code' => 'm³', 'quantity' => '12.5', 'unit_cost' => '900'])->assertCreated();
});

it('sem cronograma gerado do orçamento, avisa e não inventa pontos', function () {
    $this->b->get("/api/v1/budgets/{$this->orc}/versions/1/curve")->assertOk()
        ->assertJsonPath('data.scheduled', false)->assertJsonPath('data.points', [])->assertJsonPath('data.total', '20850.00');
});

it('distribui o custo pelos dias das atividades e fecha em 100%', function () {
    $this->b->post("/api/v1/budgets/{$this->orc}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/budgets/{$this->orc}/workflow/approve")->assertOk();
    $this->b->post("/api/v1/projects/{$this->obra}/schedule", ['origin' => 'budget', 'budget_uuid' => $this->orc, 'version' => 1])->assertCreated();

    $data = $this->b->get("/api/v1/budgets/{$this->orc}/versions/1/curve")->assertOk()->json('data');
    $points = collect($data['points']);

    expect($data['scheduled'])->toBeTrue()->and($data['unscheduled'])->toBe('0.00')->and($points)->not->toBeEmpty();
    expect($points->last())->toMatchArray(['value' => '20850.00', 'percent' => '100.00']);
    expect($points->pluck('value')->map(fn ($v) => (float) $v)->all())->toBe($points->pluck('value')->map(fn ($v) => (float) $v)->sort()->values()->all());
});

it('não deixa quem não vê orçamentos pedir a curva', function () {
    $outro = new Browser($this);
    $outro->login(Scenario::member(Scenario::tenant(['slug' => 'outra-org']), 'admin')->email)->assertOk();
    $outro->get("/api/v1/budgets/{$this->orc}/versions/1/curve")->assertNotFound();
});
