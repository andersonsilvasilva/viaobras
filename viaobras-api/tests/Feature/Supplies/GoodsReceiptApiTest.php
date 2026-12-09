<?php

use App\Models\AuditLog;
use App\Modules\Audit\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/*
 * Fase 7C — recebimento de material e estoque (FASE7C_MODELO.md, D-P161…D-P172): recebimento em partes, material
 * avariado e recusado, vínculo de item digitado ao catálogo, estorno, saída, transferência, ajuste com aprovação,
 * saldo nunca negativo, permissões e isolamento. Dados "DEMO".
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
    $this->sup = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Fornecedor'])->assertCreated()->json('data.uuid');
    $unit = $this->b->post('/api/v1/units', ['code' => 'sc', 'name' => 'saco'])->assertCreated()->json('data.id');
    $this->cement = $this->b->post('/api/v1/resources', ['kind' => 'material', 'name' => 'DEMO Cimento', 'unit_id' => $unit, 'price' => '36.00'])->assertCreated()->json('data.uuid');
    $this->labor = $this->b->post('/api/v1/resources', ['kind' => 'service', 'name' => 'DEMO Frete', 'unit_id' => $unit, 'price' => '10.00'])->assertCreated()->json('data.uuid');
});

/** Pedido emitido: 10 sacos de cimento (catálogo, R$ 30) e 4 m³ de areia digitada (R$ 50). Devolve [pedido, solicitação, item1, item2]. */
function issuedOrder(object $t, ?array $items = null): array
{
    $req = $t->b->post('/api/v1/purchase-requests', ['project_uuid' => $t->obra, 'items' => $items ?? [
        ['resource_uuid' => $t->cement, 'quantity' => '10'],
        ['description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => '4'],
    ]])->assertCreated()->json('data.uuid');
    $t->b->post("/api/v1/purchase-requests/{$req}/workflow/submit")->assertOk();
    $ids = collect($t->b->post("/api/v1/purchase-requests/{$req}/workflow/approve")->assertOk()->json('data.items'))->pluck('id')->all();
    $prices = collect($ids)->map(fn ($id, $i) => ['item_id' => $id, 'unit_price' => $i === 0 ? '30.00' : '50.00'])->all();
    $order = $t->b->post('/api/v1/purchase-orders', ['request_uuid' => $req, 'supplier_uuid' => $t->sup, 'prices' => $prices])->assertCreated()->json('data.uuid');
    $t->b->post("/api/v1/purchase-orders/{$order}/workflow/submit")->assertOk();
    $t->b->post("/api/v1/purchase-orders/{$order}/workflow/approve")->assertOk();
    $shown = $t->b->post("/api/v1/purchase-orders/{$order}/workflow/issue", ['issued_on' => '2026-11-25'])->assertOk()->json('data.items');

    return [$order, $req, $shown[0]['id'], $shown[1]['id'] ?? null];
}

function receive(object $t, string $order, array $lines, array $extra = [], ?Browser $as = null)
{
    return ($as ?? $t->b)->post("/api/v1/purchase-orders/{$order}/receipts", ['received_on' => '2026-11-25', 'lines' => $lines, ...$extra]);
}

function balanceOf(object $t, string $item = 'DEMO Cimento'): ?string
{
    foreach ($t->b->get('/api/v1/stock/balances')->json('data') as $row) {
        if ($row['item']['description'] === $item) {
            return $row['quantity'];
        }
    }

    return null;
}

it('recebe em partes, cria o depósito da obra e atende a solicitação quando tudo chegou', function () {
    [$order, $req, $i1, $i2] = issuedOrder($this);

    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '6']], ['invoice_number' => 'NF 123'])
        ->assertCreated()->assertJsonPath('data.code', 'REC-001/2026')->assertJsonPath('data.warehouse.name', 'Almoxarifado — DEMO Obra');
    $this->b->get("/api/v1/purchase-orders/{$order}")->assertJsonPath('data.status', 'partially_received')->assertJsonPath('data.items.0.quantity_received', '6.0000');
    expect(balanceOf($this))->toBe('6.0000');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'ordered');

    // não recebe além do pedido
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '5']])->assertUnprocessable();
    expect(balanceOf($this))->toBe('6.0000');

    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '4'], ['order_item_id' => $i2, 'quantity' => '4']])->assertCreated();
    $this->b->get("/api/v1/purchase-orders/{$order}")->assertJsonPath('data.status', 'received')->assertJsonCount(2, 'data.receipts');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'received');

    // a areia digitada foi recebida mas não entra no estoque; um depósito só para a obra
    expect(balanceOf($this))->toBe('10.0000')->and(balanceOf($this, 'DEMO Areia'))->toBeNull();
    expect(DB::table('warehouses')->count())->toBe(1);
    expect(AuditLog::query()->where('event', AuditEvent::STOCK_RECEIPT_POSTED)->count())->toBe(2);
});

it('recebe material avariado no estoque e deixa o recusado de fora', function () {
    [$order, , $i1] = issuedOrder($this);

    receive($this, $order, [
        ['order_item_id' => $i1, 'quantity' => '3', 'condition' => 'damaged'],
        ['order_item_id' => $i1, 'quantity' => '2', 'condition' => 'rejected'],
    ])->assertCreated()->assertJsonPath('data.items.1.condition', 'rejected');

    expect(balanceOf($this))->toBe('3.0000');
    $this->b->get("/api/v1/purchase-orders/{$order}")->assertJsonPath('data.items.0.quantity_received', '3.0000')->assertJsonPath('data.status', 'partially_received');
});

it('liga o item digitado a um material do catálogo no recebimento, e só material', function () {
    [$order, , , $i2] = issuedOrder($this);

    receive($this, $order, [['order_item_id' => $i2, 'quantity' => '4', 'resource_uuid' => $this->labor]])->assertUnprocessable();
    expect(DB::table('inventory_items')->count())->toBe(0);

    receive($this, $order, [['order_item_id' => $i2, 'quantity' => '4', 'resource_uuid' => $this->cement]])->assertCreated();
    expect(balanceOf($this))->toBe('4.0000');
});

it('só recebe pedido emitido, com data válida e sem item de outro pedido', function () {
    [$order, , $i1] = issuedOrder($this);
    [$other, , $j1] = issuedOrder($this);

    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '1']], ['received_on' => '2026-11-26'])->assertUnprocessable();
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '1']], ['received_on' => '2026-11-24'])->assertUnprocessable();
    receive($this, $order, [['order_item_id' => $j1, 'quantity' => '1']])->assertUnprocessable();
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '1', 'condition' => 'rejected']])->assertUnprocessable();

    $draft = $this->b->post('/api/v1/purchase-requests', ['project_uuid' => $this->obra, 'items' => [['description' => 'DEMO x', 'unit_code' => 'UN', 'quantity' => '1']]])->json('data.uuid');
    expect(DB::table('goods_receipts')->count())->toBe(0)->and($draft)->not->toBeNull();
});

it('estorna o recebimento e devolve o pedido e a solicitação, mas não se o material já saiu', function () {
    [$order, $req, $i1, $i2] = issuedOrder($this);
    $first = receive($this, $order, [['order_item_id' => $i1, 'quantity' => '10'], ['order_item_id' => $i2, 'quantity' => '4']])->assertCreated()->json('data.uuid');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'received');
    $item = $this->b->get('/api/v1/stock/balances')->json('data.0.item.uuid');
    $wh = $this->b->get('/api/v1/warehouses')->json('data.0.uuid');

    $this->b->post('/api/v1/stock/issues', ['warehouse_uuid' => $wh, 'withdrawn_by' => 'DEMO Zé', 'lines' => [['item_uuid' => $item, 'quantity' => '3']]])->assertCreated();
    $this->b->post("/api/v1/receipts/{$first}/cancel", ['reason' => 'DEMO erro'])->assertUnprocessable();
    expect(balanceOf($this))->toBe('7.0000');

    $this->b->post('/api/v1/stock/adjustments', ['warehouse_uuid' => $wh, 'item_uuid' => $item, 'reason' => 'correction', 'delta' => '3', 'notes' => 'DEMO devolvido'])->assertCreated();
    $this->b->post("/api/v1/receipts/{$first}/cancel", [])->assertUnprocessable();
    $this->b->post("/api/v1/receipts/{$first}/cancel", ['reason' => 'DEMO nota errada'])->assertOk()->assertJsonPath('data.status', 'canceled');

    expect(balanceOf($this))->toBe('0.0000');
    $this->b->get("/api/v1/purchase-orders/{$order}")->assertJsonPath('data.status', 'issued')->assertJsonPath('data.items.0.quantity_received', '0.0000');
    $this->b->get("/api/v1/purchase-requests/{$req}")->assertJsonPath('data.status', 'ordered');
    $this->b->post("/api/v1/receipts/{$first}/cancel", ['reason' => 'de novo'])->assertUnprocessable();
    expect(AuditLog::query()->where('event', AuditEvent::STOCK_RECEIPT_CANCELED)->count())->toBe(1);
});

it('dá saída, não deixa o saldo ficar negativo e transfere entre depósitos da empresa', function () {
    [$order, , $i1] = issuedOrder($this);
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '10']])->assertCreated();
    $item = $this->b->get('/api/v1/stock/balances')->json('data.0.item.uuid');
    $wh = $this->b->get('/api/v1/warehouses')->json('data.0.uuid');

    $this->b->post('/api/v1/stock/issues', ['warehouse_uuid' => $wh, 'lines' => [['item_uuid' => $item, 'quantity' => '1']]])->assertUnprocessable(); // sem quem retirou
    $this->b->post('/api/v1/stock/issues', ['warehouse_uuid' => $wh, 'withdrawn_by' => 'DEMO Zé', 'project_uuid' => $this->obra, 'lines' => [['item_uuid' => $item, 'quantity' => '11']]])
        ->assertUnprocessable();
    expect(balanceOf($this))->toBe('10.0000');
    $this->b->post('/api/v1/stock/issues', ['warehouse_uuid' => $wh, 'withdrawn_by' => 'DEMO Zé', 'project_uuid' => $this->obra, 'lines' => [['item_uuid' => $item, 'quantity' => '4']]])
        ->assertCreated()->assertJsonPath('data.kind', 'issue')->assertJsonPath('data.items.0.quantity', '-4.0000');

    $extra = $this->b->post('/api/v1/warehouses', ['name' => 'DEMO Central', 'company_uuid' => $this->co])->assertCreated()->assertJsonPath('data.code', 'ALM-002')->json('data.uuid');
    $this->b->post('/api/v1/stock/transfers', ['from_uuid' => $wh, 'to_uuid' => $wh, 'lines' => [['item_uuid' => $item, 'quantity' => '1']]])->assertUnprocessable();
    $this->b->post('/api/v1/stock/transfers', ['from_uuid' => $wh, 'to_uuid' => $extra, 'lines' => [['item_uuid' => $item, 'quantity' => '2']]])->assertCreated();

    $rows = collect($this->b->get('/api/v1/stock/balances')->json('data'))->mapWithKeys(fn ($r) => [$r['warehouse']['uuid'] => $r['quantity']]);
    expect($rows[$wh])->toBe('4.0000')->and($rows[$extra])->toBe('2.0000');
    expect($this->b->get('/api/v1/stock/movements')->json('data.0.kind'))->toBe('transfer_in');
    expect(DB::table('inventory_balances')->where('warehouse_id', DB::table('warehouses')->where('uuid', $extra)->value('id'))->value('average_cost'))->toEqual('30.0000');
});

it('calcula o custo médio ponderado nas entradas', function () {
    [$o1, , $a1] = issuedOrder($this);
    receive($this, $o1, [['order_item_id' => $a1, 'quantity' => '10']])->assertCreated();
    [$o2, , $b1] = issuedOrder($this);
    $this->b->get("/api/v1/purchase-orders/{$o2}"); // pedido 2 também a R$ 30: custo médio permanece
    receive($this, $o2, [['order_item_id' => $b1, 'quantity' => '10']])->assertCreated();

    $row = $this->b->get('/api/v1/stock/balances')->json('data.0');
    expect($row['quantity'])->toBe('20.0000')->and($row['average_cost'])->toBe('30.0000')->and($row['total_value'])->toBe('600.00');
});

it('ajusta por contagem, e perda ou diferença para menos esperam aprovação', function () {
    [$order, , $i1] = issuedOrder($this);
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '10']])->assertCreated();
    $item = $this->b->get('/api/v1/stock/balances')->json('data.0.item.uuid');
    $wh = $this->b->get('/api/v1/warehouses')->json('data.0.uuid');
    $base = ['warehouse_uuid' => $wh, 'item_uuid' => $item];

    $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'count', 'counted_quantity' => '12'])->assertUnprocessable(); // sem motivo escrito
    $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'count', 'counted_quantity' => '10', 'notes' => 'DEMO'])->assertUnprocessable(); // sem diferença
    $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'loss', 'delta' => '2', 'notes' => 'DEMO'])->assertUnprocessable(); // perda não aumenta

    $up = $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'count', 'counted_quantity' => '12', 'notes' => 'DEMO contagem'])
        ->assertCreated()->assertJsonPath('data.status', 'applied')->assertJsonPath('data.delta', '2.0000');
    expect(balanceOf($this))->toBe('12.0000')->and($up->json('data.code'))->toBe('AJU-001/2026');

    $loss = $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'loss', 'delta' => '-5', 'notes' => 'DEMO perda'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.uuid');
    expect(balanceOf($this))->toBe('12.0000');
    $this->b->get('/api/v1/stock/summary')->assertJsonPath('data.adjustments_pending', 1);

    $this->b->post("/api/v1/stock/adjustments/{$loss}/decide", ['approve' => false])->assertUnprocessable();
    $this->b->post("/api/v1/stock/adjustments/{$loss}/decide", ['approve' => true, 'note' => 'DEMO ok'])
        ->assertOk()->assertJsonPath('data.status', 'applied')->assertJsonPath('data.approved_by_creator', true);
    expect(balanceOf($this))->toBe('7.0000');
    $this->b->post("/api/v1/stock/adjustments/{$loss}/decide", ['approve' => true])->assertUnprocessable();

    $big = $this->b->post('/api/v1/stock/adjustments', $base + ['reason' => 'damage', 'delta' => '-9', 'notes' => 'DEMO'])->json('data.uuid');
    $this->b->post("/api/v1/stock/adjustments/{$big}/decide", ['approve' => true])->assertUnprocessable(); // deixaria o saldo negativo
    $this->b->post("/api/v1/stock/adjustments/{$big}/decide", ['approve' => false, 'note' => 'DEMO recusado'])->assertOk()->assertJsonPath('data.status', 'rejected');
    expect(AuditLog::query()->where('event', AuditEvent::STOCK_ADJUSTMENT_DECIDED)->count())->toBe(2);
});

it('mostra o que estiver abaixo do estoque mínimo', function () {
    [$order, , $i1] = issuedOrder($this);
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '10']])->assertCreated();
    $item = $this->b->get('/api/v1/stock/balances')->json('data.0.item.uuid');

    $this->b->put("/api/v1/stock/items/{$item}", ['min_stock' => '-1'])->assertUnprocessable();
    $this->b->put("/api/v1/stock/items/{$item}", ['min_stock' => '15'])->assertOk()->assertJsonPath('data.min_stock', '15.0000');
    $this->b->get('/api/v1/stock/balances?below_minimum=1')->assertJsonPath('data.0.below_minimum', true);
    $this->b->get('/api/v1/stock/summary')->assertJsonPath('data.below_minimum', 1);
});

it('respeita as permissões, o acesso à obra e isola as organizações', function () {
    [$order, , $i1] = issuedOrder($this);

    $make = function (array $permissions, bool $access = true) {
        static $n = 0;
        $role = 'demo-stock-'.(++$n);
        Concerns::role($this->A, $role, ['projects.view', 'supplies.view', ...$permissions]);
        $user = Scenario::member($this->A, $role);
        if ($access) {
            DB::table('user_project_access')->insert(['tenant_id' => $this->A->id, 'user_id' => $user->id, 'access_level' => 'edit', 'granted_by' => $this->admin->id,
                'project_id' => DB::table('projects')->where('uuid', $this->obra)->value('id'), 'created_at' => now(), 'updated_at' => now()]);
        }
        $browser = new Browser($this);
        $browser->login($user->email)->assertOk();

        return $browser;
    };

    $viewer = $make(['stock.view']);
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '1']], [], $viewer)->assertForbidden();

    $receiver = $make(['supplies.receive']);
    receive($this, $order, [['order_item_id' => $i1, 'quantity' => '5']], [], $receiver)->assertCreated();
    $receiver->get('/api/v1/stock/balances')->assertForbidden(); // sem stock.view

    $keeper = $make(['stock.view', 'stock.manage']);
    $wh = $keeper->get('/api/v1/warehouses')->assertOk()->json('data.0.uuid');
    $item = $keeper->get('/api/v1/stock/balances')->json('data.0.item.uuid');
    $loss = $keeper->post('/api/v1/stock/adjustments', ['warehouse_uuid' => $wh, 'item_uuid' => $item, 'reason' => 'loss', 'delta' => '-1', 'notes' => 'DEMO'])->assertCreated()->json('data.uuid');
    $keeper->post("/api/v1/stock/adjustments/{$loss}/decide", ['approve' => true])->assertForbidden(); // sem stock.adjust
    $make(['stock.view', 'stock.adjust'])->post("/api/v1/stock/adjustments/{$loss}/decide", ['approve' => true])->assertOk();

    // sem acesso à obra: nem vê o depósito nem o recebimento
    $blind = $make(['stock.view', 'supplies.receive'], access: false);
    expect($blind->get('/api/v1/warehouses')->json('data'))->toBe([]);
    $blind->get('/api/v1/purchase-orders/'.$order)->assertNotFound();

    // outra organização não enxerga nada
    $B = Scenario::tenant(['slug' => 'outra-org']);
    $other = new Browser($this);
    $other->login(Scenario::member($B, 'admin')->email)->assertOk();
    expect($other->get('/api/v1/warehouses')->json('data'))->toBe([])->and($other->get('/api/v1/stock/balances')->json('data'))->toBe([]);
    $other->get("/api/v1/purchase-orders/{$order}")->assertNotFound();
});
