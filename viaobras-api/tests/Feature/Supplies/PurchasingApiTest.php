<?php

use App\Models\AuditLog;
use App\Modules\Audit\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/*
 * Fase 7B — cotações e pedidos de compra (FASE7B_MODELO.md, D-P151…D-P160): cotação com comparação de preços, pedido por
 * fornecedor, pedido direto, aprovação em um ou dois níveis, lançamento no Financeiro, liberação da solicitação e
 * permissões. Dados "DEMO".
 */

beforeEach(function () {
    $this->travelTo('2026-11-25 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $this->supA = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Fornecedor A'])->assertCreated()->json('data.uuid');
    $this->supB = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '45723174000110', 'legal_name' => 'DEMO Fornecedor B'])->assertCreated()->json('data.uuid');
});

/** Solicitação aprovada com dois itens (10 de areia, 4 de brita); devolve [uuid, idItem1, idItem2]. */
function approvedRequest(object $t): array
{
    $uuid = $t->b->post('/api/v1/purchase-requests', ['project_uuid' => $t->obra, 'items' => [
        ['description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => '10'],
        ['description' => 'DEMO Brita', 'unit_code' => 'M3', 'quantity' => '4'],
    ]])->assertCreated()->json('data.uuid');
    $t->b->post("/api/v1/purchase-requests/{$uuid}/workflow/submit")->assertOk();
    $items = $t->b->post("/api/v1/purchase-requests/{$uuid}/workflow/approve")->assertOk()->json('data.items');

    return [$uuid, $items[0]['id'], $items[1]['id']];
}

function purchaser(object $t, array $permissions): Browser
{
    static $n = 0;
    $role = 'demo-buyer-'.(++$n);
    Concerns::role($t->A, $role, ['projects.view', 'supplies.view', ...$permissions]);
    $user = Scenario::member($t->A, $role);
    DB::table('user_project_access')->insert(['tenant_id' => $t->A->id, 'user_id' => $user->id, 'access_level' => 'edit', 'granted_by' => $t->admin->id,
        'project_id' => DB::table('projects')->where('uuid', $t->obra)->value('id'), 'created_at' => now(), 'updated_at' => now()]);
    $browser = new Browser($t);
    $browser->login($user->email)->assertOk();

    return $browser;
}

function quotedRequest(object $t): array
{
    [$req, $i1, $i2] = approvedRequest($t);
    $q = $t->b->post('/api/v1/quotations', ['request_uuid' => $req])->assertCreated()->json('data.uuid');

    return [$req, $q, $i1, $i2];
}

it('abre a cotação, compara preços por item e gera um pedido por fornecedor', function () {
    [$req, $q, $i1, $i2] = quotedRequest($this);

    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'quoting');
    $this->b->put("/api/v1/quotations/{$q}/suppliers", ['supplier_uuid' => $this->supA, 'delivery_days' => 5, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '50.00'], ['item_id' => $i2, 'unit_price' => '80.00']]])->assertOk();
    $show = $this->b->put("/api/v1/quotations/{$q}/suppliers", ['supplier_uuid' => $this->supB, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '45.50'], ['item_id' => $i2, 'unit_price' => '90.00']]])->assertOk();

    $show->assertJsonPath('data.items.0.lowest', $this->supB)->assertJsonPath('data.items.1.lowest', $this->supA)
        ->assertJsonPath('data.suppliers.0.total', '820.00')->assertJsonPath('data.suppliers.1.total', '815.00');

    $this->b->post("/api/v1/quotations/{$q}/order", ['choices' => [
        ['item_id' => $i1, 'supplier_uuid' => $this->supB], ['item_id' => $i2, 'supplier_uuid' => $this->supA]]])
        ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonCount(2, 'data.orders');

    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'ordered');
    expect(DB::table('purchase_orders')->orderBy('id')->pluck('total_value')->map(fn ($v) => (string) $v)->all())->toBe(['455.00', '320.00']);
    expect(AuditLog::query()->where('event', AuditEvent::QUOTATION_STATUS_CHANGED)->exists())->toBeTrue();
});

it('não deixa gerar pedido de item sem preço do fornecedor escolhido', function () {
    [, $q, $i1, $i2] = quotedRequest($this);
    $this->b->put("/api/v1/quotations/{$q}/suppliers", ['supplier_uuid' => $this->supA, 'prices' => [['item_id' => $i1, 'unit_price' => '50.00']]])->assertOk();

    $this->b->post("/api/v1/quotations/{$q}/order", ['choices' => [['item_id' => $i2, 'supplier_uuid' => $this->supA]]])->assertUnprocessable();
    expect(DB::table('purchase_orders')->count())->toBe(0);
});

it('cancela a cotação com motivo e devolve a solicitação a aprovada', function () {
    [$req, $q] = quotedRequest($this);

    $this->b->post("/api/v1/quotations/{$q}/cancel", [])->assertUnprocessable();
    $this->b->post("/api/v1/quotations/{$q}/cancel", ['reason' => 'DEMO desistência'])->assertOk()->assertJsonPath('data.status', 'canceled');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'approved');
});

it('cria pedido direto, sem cotação, e aprova em um nível abaixo do limite', function () {
    [$req, $i1, $i2] = approvedRequest($this);
    $order = $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supA, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '10.00'], ['item_id' => $i2, 'unit_price' => '20.00']]])
        ->assertCreated()->assertJsonPath('data.direct', true)->assertJsonPath('data.status', 'draft')->assertJsonPath('data.total_value', '180.00')
        ->json('data.uuid');

    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/submit")->assertOk()->assertJsonPath('data.two_levels', false);
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertOk()->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approvals.0.by_creator', true);
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/issue", ['issued_on' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'issued');
});

it('exige dois aprovadores diferentes acima do limite', function () {
    $this->b->put('/api/v1/tenant/settings/purchasing.two_level_limit', ['value' => '100'])->assertOk();
    [$req, $i1, $i2] = approvedRequest($this);
    $order = $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supA, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '10.00'], ['item_id' => $i2, 'unit_price' => '20.00']]])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/submit")->assertOk()->assertJsonPath('data.two_levels', true);

    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertOk()->assertJsonPath('data.status', 'pending');
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertForbidden()->assertJsonPath('error.code', 'second_level_other_person');

    $second = purchaser($this, ['supplies.order_approve']);
    $second->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertOk()->assertJsonPath('data.status', 'approved');
});

it('recusar o pedido libera a solicitação e cancelar emitido exige motivo', function () {
    [$req, $i1, $i2] = approvedRequest($this);
    $prices = ['prices' => [['item_id' => $i1, 'unit_price' => '10.00'], ['item_id' => $i2, 'unit_price' => '20.00']]];
    $order = $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supA] + $prices)->assertCreated()->json('data.uuid');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'ordered');

    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/reject", [])->assertUnprocessable();
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/reject", ['reason' => 'DEMO preço alto'])->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'approved');

    $again = $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supB] + $prices)->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/purchase-orders/{$again}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/purchase-orders/{$again}/workflow/approve")->assertOk();
    $this->b->post("/api/v1/purchase-orders/{$again}/workflow/issue")->assertOk();
    $this->b->post("/api/v1/purchase-orders/{$again}/workflow/cancel", [])->assertUnprocessable();
    $this->b->post("/api/v1/purchase-orders/{$again}/workflow/cancel", ['reason' => 'DEMO fornecedor desistiu'])->assertOk()->assertJsonPath('data.status', 'canceled');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'approved');
});

it('lança o pedido no Financeiro uma vez só e impede cancelar com título vigente', function () {
    [$req, $i1, $i2] = approvedRequest($this);
    $order = $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supA, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '10.00'], ['item_id' => $i2, 'unit_price' => '20.00']]])->assertCreated()->json('data.uuid');

    $this->b->post("/api/v1/purchase-orders/{$order}/title", ['due_date' => '2026-12-20'])->assertUnprocessable(); // ainda rascunho
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertOk();

    $this->b->post("/api/v1/purchase-orders/{$order}/title", ['due_date' => '2026-12-20'])->assertCreated()->assertJsonPath('data.title.status', 'open');
    expect(DB::table('accounts_payable')->count())->toBe(1);
    expect((string) DB::table('accounts_payable')->value('amount'))->toBe('180.00');
    $this->b->post("/api/v1/purchase-orders/{$order}/title", ['due_date' => '2026-12-20'])->assertUnprocessable();
    $this->b->post("/api/v1/purchase-orders/{$order}/workflow/cancel", ['reason' => 'DEMO'])->assertUnprocessable();
    expect(AuditLog::query()->where('event', AuditEvent::PURCHASE_ORDER_BILLED)->exists())->toBeTrue();
});

it('respeita as permissões e isola as organizações', function () {
    [$req, $q] = quotedRequest($this);
    $viewer = purchaser($this, []);

    $viewer->post('/api/v1/quotations', ['request_uuid' => $req])->assertForbidden();
    $viewer->get("/api/v1/quotations/{$q}")->assertOk()->assertJsonPath('data.abilities.manage', false);
    $viewer->put("/api/v1/quotations/{$q}/suppliers", ['supplier_uuid' => $this->supA, 'prices' => []])->assertForbidden();
    $viewer->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $this->supA, 'prices' => [['item_id' => 1, 'unit_price' => '1.00']]])->assertForbidden();

    $B = Scenario::tenant(['slug' => 'outra-org']);
    $other = Scenario::member($B, 'admin');
    $outsider = new Browser($this);
    $outsider->login($other->email)->assertOk();
    $outsider->get("/api/v1/quotations/{$q}")->assertNotFound();
    $outsider->get('/api/v1/purchase-orders')->assertOk()->assertJsonPath('meta.total', 0);
});

it('só aceita fornecedor da empresa da obra', function () {
    [$req, $i1, $i2] = approvedRequest($this);
    $co2 = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra Empresa', 'document_number' => '45723174000110'])->json('data.uuid');
    $foreign = $this->b->post('/api/v1/suppliers', ['company_uuid' => $co2, 'type' => 'company', 'document_number' => '60701190000104', 'legal_name' => 'DEMO Outro'])->assertCreated()->json('data.uuid');

    $this->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $foreign, 'prices' => [
        ['item_id' => $i1, 'unit_price' => '10.00'], ['item_id' => $i2, 'unit_price' => '20.00']]])->assertUnprocessable();
    expect(DB::table('purchase_orders')->count())->toBe(0);
});
