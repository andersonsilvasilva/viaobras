<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Custos da obra no cartão e na aba Geral, e totais do topo da lista de obras. Dados "DEMO". */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02', 'contract_value' => '1000.00'])->assertCreated()->json('data.uuid');
    $this->supplier = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Fornecedor'])->assertCreated()->json('data.uuid');
    $this->account = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $this->co, 'name' => 'DEMO Banco', 'kind' => 'bank', 'opening_balance' => '1000.00', 'opening_date' => '2026-01-01'])->assertCreated()->json('data.uuid');
});

function projectPayable(object $t, string $amount, string $due): array
{
    return $t->b->post('/api/v1/finance/payables', ['company_uuid' => $t->co, 'supplier_uuid' => $t->supplier, 'project_uuid' => $t->obra,
        'description' => 'DEMO Cimento', 'amount' => $amount, 'due_date' => $due])->assertCreated()->json('data');
}

it('soma o custo da obra, o pago, o que vence hoje e o pago hoje, sem contar cancelado', function () {
    $paid = projectPayable($this, '300.00', '2026-12-03');
    projectPayable($this, '200.00', '2026-12-20');
    $canceled = projectPayable($this, '999.00', '2026-12-03');
    $this->b->post("/api/v1/finance/payables/{$canceled['uuid']}/cancel", ['reason' => 'DEMO erro'])->assertOk();
    $this->b->post("/api/v1/finance/payables/{$paid['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '100.00'])->assertCreated();

    $this->b->get("/api/v1/projects/{$this->obra}")->assertOk()
        ->assertJsonPath('data.cost_total', '500.00')->assertJsonPath('data.cost_paid', '100.00')
        ->assertJsonPath('data.due_today', '200.00')->assertJsonPath('data.paid_today', '100.00');

    $this->b->get('/api/v1/projects')->assertOk()->assertJsonPath('data.0.cost_total', '500.00')
        ->assertJsonPath('totals.expenses_open', '400.00')->assertJsonPath('totals.expenses_due_today', '200.00')
        ->assertJsonPath('totals.health.percent', 50)->assertJsonPath('totals.health.contract', '1000.00')->assertJsonPath('totals.revenues_open', '0.00');
});

it('não mostra custos a quem não tem permissão do Financeiro', function () {
    projectPayable($this, '300.00', '2026-12-03');
    Concerns::role($this->A, 'demo-viewer', ['projects.view', 'projects.manage']);
    $viewer = new Browser($this);
    $viewer->login(Scenario::member($this->A, 'demo-viewer')->email)->assertOk();

    $detail = $viewer->get("/api/v1/projects/{$this->obra}")->assertOk()->json('data');
    expect($detail)->not->toHaveKey('cost_total')->and($detail)->not->toHaveKey('due_today');
    expect($viewer->get('/api/v1/projects')->assertOk()->json('totals.expenses_open'))->toBeNull();
    expect(DB::table('accounts_payable')->count())->toBe(1);
});
