<?php

use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use App\Models\UserProjectAccess;
use App\Modules\Audit\AuditEvent;
use App\Modules\Finance\Services\OfxParser;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Fase 8A — contas a pagar e a receber: parcelas, baixa, estorno, acesso e isolamento. Dados "DEMO". */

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
    $this->customer = $this->b->post('/api/v1/customers', ['company_uuid' => $this->co, 'type' => 'person', 'name' => 'DEMO Cliente'])->assertCreated()->json('data.uuid');
    $this->account = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $this->co, 'name' => 'DEMO Banco', 'kind' => 'bank',
        'opening_balance' => '1000.00', 'opening_date' => '2026-01-01'])->assertCreated()->json('data.uuid');
});

/** @param array<string, mixed> $extra */
function payable(object $t, array $extra = []): array
{
    return $t->b->post('/api/v1/finance/payables', ['company_uuid' => $t->co, 'supplier_uuid' => $t->supplier,
        'description' => 'DEMO Cimento', 'amount' => '100.00', 'due_date' => '2026-12-10', ...$extra])->assertCreated()->json('data');
}

it('divide o total em parcelas mensais e deixa os centavos na última', function () {
    $first = payable($this, ['amount' => '100.00', 'installments' => 3, 'due_date' => '2026-12-31']);

    $rows = $this->b->get('/api/v1/finance/payables')->assertOk()->json('data');

    expect($first['installments_total'])->toBe(3)
        ->and(array_column($rows, 'amount'))->toBe(['33.33', '33.33', '33.34'])
        ->and(array_column($rows, 'due_date'))->toBe(['2026-12-31', '2027-01-31', '2027-02-28'])
        ->and(array_column($rows, 'status'))->toBe(['open', 'open', 'open']);
});

it('baixa parcial e total com juros, multa e desconto; o saldo da conta acompanha', function () {
    $title = payable($this);
    $url = "/api/v1/finance/payables/{$title['uuid']}";

    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00', 'interest' => '2.00', 'method' => 'pix'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'partial')
        ->assertJsonPath('data.balance', '62.00')
        ->assertJsonPath('data.transactions.0.kind', 'payment');
    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '60.00', 'discount' => '2.00'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.balance', '0.00')
        ->assertJsonPath('data.amount_paid', '100.00');

    $this->b->get('/api/v1/finance/accounts')->assertJsonPath('data.0.balance', '900.00');
    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '1.00'])->assertStatus(422);
});

it('recusa baixa maior que o saldo, com data futura ou por conta de outra empresa, sem gravar nada', function () {
    $title = payable($this);
    $url = "/api/v1/finance/payables/{$title['uuid']}/settlements";
    $other = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra', 'document_number' => '11444777000161'])->json('data.uuid');
    $foreign = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $other, 'name' => 'DEMO Caixa', 'kind' => 'cash', 'opening_date' => '2026-01-01'])->json('data.uuid');

    $this->b->post($url, ['account_uuid' => $this->account, 'amount' => '100.01'])->assertStatus(422)->assertJsonPath('error.code', 'domain_rule');
    $this->b->post($url, ['account_uuid' => $this->account, 'amount' => '10.00', 'occurred_on' => '2026-12-04'])->assertStatus(422);
    $this->b->post($url, ['account_uuid' => $foreign, 'amount' => '10.00'])->assertStatus(422);

    expect(DB::table('financial_transactions')->count())->toBe(0);
});

it('estorna uma vez, devolve o saldo do título e da conta e mantém o movimento original', function () {
    $title = payable($this);
    $url = "/api/v1/finance/payables/{$title['uuid']}";
    $payment = $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '100.00'])->json('data.transactions.0.uuid');

    $this->b->post("/api/v1/finance/transactions/{$payment}/reversal", [])->assertStatus(422);
    $reversal = $this->b->post("/api/v1/finance/transactions/{$payment}/reversal", ['reason' => 'DEMO lançado em duplicidade'])
        ->assertCreated()->assertJsonPath('data.direction', 'in')->json('data.uuid');

    $this->b->get($url)->assertJsonPath('data.status', 'open')->assertJsonPath('data.balance', '100.00')
        ->assertJsonPath('data.transactions.0.reversed', true)->assertJsonCount(2, 'data.transactions');
    $this->b->get('/api/v1/finance/accounts')->assertJsonPath('data.0.balance', '1000.00');
    $this->b->post("/api/v1/finance/transactions/{$payment}/reversal", ['reason' => 'DEMO de novo'])->assertStatus(422);
    $this->b->post("/api/v1/finance/transactions/{$reversal}/reversal", ['reason' => 'DEMO estorno do estorno'])->assertStatus(422);

    $events = app(TenantContext::class)->run($this->A, fn () => AuditLog::query()->where('event', 'like', 'finance.%')->pluck('event')->all());
    expect($events)->toEqualCanonicalizing(['finance.settled', 'finance.reversed']);
});

it('movimentação é só inserção', function () {
    $title = payable($this);
    $this->b->post("/api/v1/finance/payables/{$title['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '10.00'])->assertCreated();

    app(TenantContext::class)->run($this->A, function (): void {
        expect(fn () => FinancialTransaction::query()->update(['amount' => '1']))->toThrow(LogicException::class)
            ->and(fn () => FinancialTransaction::query()->first()->delete())->toThrow(LogicException::class);
    });
});

it('depois de movimentado só muda vencimento e anotações, e só cancela sem valor pago', function () {
    $title = payable($this);
    $url = "/api/v1/finance/payables/{$title['uuid']}";
    $this->b->put($url, ['amount' => '120.00'])->assertOk()->assertJsonPath('data.amount', '120.00');
    $payment = $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '20.00'])->json('data.transactions.0.uuid');

    $this->b->put($url, ['amount' => '130.00'])->assertStatus(422)->assertJsonPath('error.code', 'domain_rule');
    $this->b->put($url, ['due_date' => '2027-01-15', 'notes' => 'DEMO renegociado'])->assertOk()->assertJsonPath('data.due_date', '2027-01-15');
    $this->b->post("{$url}/cancel", ['reason' => 'DEMO'])->assertStatus(422);
    $centerA = $this->b->post('/api/v1/finance/cost-centers', ['code' => 'ADM', 'name' => 'DEMO Administração'])->assertCreated()->json('data.uuid');
    $this->b->put($url, ['allocations' => [['cost_center_uuid' => $centerA, 'percent' => '100']]])->assertOk(); // o rateio muda mesmo com baixa

    $this->b->post("/api/v1/finance/transactions/{$payment}/reversal", ['reason' => 'DEMO'])->assertCreated();
    $this->b->post("{$url}/cancel", ['reason' => 'DEMO compra desfeita'])->assertOk()
        ->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.balance', '0.00');

    $events = app(TenantContext::class)->run($this->A, fn () => AuditLog::query()->where('event', 'like', 'finance.%')->distinct()->pluck('event')->all());
    expect($events)->toEqualCanonicalizing(array_values(array_diff(AuditEvent::finance(), [AuditEvent::FINANCE_TRANSFERRED, AuditEvent::FINANCE_TRANSFER_CANCELED])));
});

it('confere empresa, parte, categoria e contrato do lançamento', function () {
    $other = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra', 'document_number' => '11444777000161'])->json('data.uuid');
    $income = $this->b->post('/api/v1/finance/categories', ['name' => 'DEMO Vendas', 'kind' => 'income'])->assertCreated()->json('data.uuid');
    $project = $this->b->post('/api/v1/projects', ['company_uuid' => $other, 'name' => 'DEMO Obra de outra', 'start_date' => '2026-03-02'])->json('data.uuid');
    $base = ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'description' => 'DEMO', 'amount' => '10', 'due_date' => '2026-12-10'];

    foreach ([['company_uuid' => $other], ['category_uuid' => $income], ['project_uuid' => $project]] as $wrong) {
        $this->b->post('/api/v1/finance/payables', [...$base, ...$wrong])->assertStatus(422)->assertJsonPath('error.code', 'domain_rule');
    }
    $this->b->post('/api/v1/finance/receivables', $base)->assertStatus(422);
    // contrato de cliente não serve para conta a pagar
    $own = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->json('data.uuid');
    $contract = $this->b->post('/api/v1/contracts', ['project_uuid' => $own, 'kind' => 'customer', 'customer_uuid' => $this->customer,
        'object' => 'DEMO Execução', 'starts_at' => '2026-03-01'])->assertCreated()->json('data.uuid');
    $this->b->post('/api/v1/finance/payables', [...$base, 'project_uuid' => $own, 'contract_uuid' => $contract])->assertStatus(422)->assertJsonPath('error.code', 'domain_rule');

    expect(DB::table('accounts_payable')->count())->toBe(0);
});

it('resume vencidos, próximos, saldo e fluxo de caixa, e leva os totais à Visão geral', function () {
    payable($this, ['amount' => '50.00', 'due_date' => '2026-11-20']);
    payable($this, ['amount' => '70.00', 'due_date' => '2027-01-10']);
    $receivable = $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer,
        'description' => 'DEMO Medição', 'amount' => '500.00', 'due_date' => '2026-12-05'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/finance/receivables/{$receivable}/settlements", ['account_uuid' => $this->account, 'amount' => '200.00'])->assertCreated();

    $summary = $this->b->get('/api/v1/finance/summary')->assertOk()
        ->assertJsonPath('data.payables.open', ['count' => 2, 'value' => '120.00'])
        ->assertJsonPath('data.payables.overdue', ['count' => 1, 'value' => '50.00'])
        ->assertJsonPath('data.receivables.next_7_days', ['count' => 1, 'value' => '300.00'])
        ->assertJsonPath('data.balance', '1200.00')
        ->json('data.cash_flow');
    $month = collect($summary)->keyBy('month');

    expect($month['2026-12'])->toMatchArray(['realized_in' => '200.00', 'realized_out' => '0.00', 'forecast_in' => '300.00', 'forecast_out' => '50.00'])
        ->and($month['2027-01']['forecast_out'])->toBe('70.00');
    $this->b->get('/api/v1/overview')->assertJsonPath('data.finance.balance', '1200.00')->assertJsonPath('data.finance.payables.overdue.value', '50.00');
});

it('segue o acesso por obra; saldo e extrato só para quem vê todas as obras', function () {
    $mine = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Liberada', 'start_date' => '2026-03-02'])->json('data.uuid');
    $hidden = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Outra', 'start_date' => '2026-03-02'])->json('data.uuid');
    payable($this, ['project_uuid' => $mine, 'description' => 'DEMO visível']);
    $secret = payable($this, ['project_uuid' => $hidden, 'description' => 'DEMO escondida']);
    Concerns::role($this->A, 'demo-finance', ['finance.view', 'finance.manage', 'finance.pay', 'projects.view']);
    $user = Scenario::member($this->A, 'demo-finance');
    app(TenantContext::class)->run($this->A, function () use ($user, $mine): void {
        (new UserProjectAccess)->forceFill(['user_id' => $user->id, 'access_level' => 'view', 'granted_by' => $this->admin->id,
            'project_id' => DB::table('projects')->where('uuid', $mine)->value('id')])->save();
    });
    $browser = new Browser($this);
    $browser->login($user->email)->assertOk();

    $browser->get('/api/v1/finance/payables')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.description', 'DEMO visível');
    $browser->get("/api/v1/finance/payables/{$secret['uuid']}")->assertNotFound();
    $browser->get('/api/v1/finance/accounts')->assertOk()->assertJsonPath('data.0.balance', null);
    $browser->get('/api/v1/finance/summary')->assertOk()->assertJsonPath('data.balance', null)->assertJsonPath('data.cash_flow', null);
    $browser->get('/api/v1/finance/transactions')->assertForbidden();
    // nível "view" na obra não permite lançar nela
    $browser->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'project_uuid' => $mine,
        'description' => 'DEMO', 'amount' => '1', 'due_date' => '2026-12-10'])->assertForbidden();
});

it('finance.all dá o financeiro de todas as obras sem permitir editar as obras', function () {
    $mine = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Primeira', 'start_date' => '2026-03-02'])->json('data.uuid');
    $other = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Segunda', 'start_date' => '2026-03-02'])->json('data.uuid');
    payable($this, ['project_uuid' => $mine, 'description' => 'DEMO um']);
    $second = payable($this, ['project_uuid' => $other, 'description' => 'DEMO dois']);
    Concerns::role($this->A, 'demo-financeiro', ['finance.view', 'finance.manage', 'finance.pay', 'finance.all', 'projects.view']);
    $user = Scenario::member($this->A, 'demo-financeiro');
    $browser = new Browser($this);
    $browser->login($user->email)->assertOk();

    expect($user->can('projects.manage'))->toBeFalse();
    $browser->get('/api/v1/finance/payables')->assertOk()->assertJsonCount(2, 'data');
    $browser->get("/api/v1/finance/payables/{$second['uuid']}")->assertOk()->assertJsonPath('data.abilities.settle', true);
    $browser->get('/api/v1/finance/accounts')->assertOk()->assertJsonPath('data.0.balance', '1000.00');
    $browser->get('/api/v1/finance/transactions')->assertOk();
    $browser->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Nova', 'start_date' => '2026-03-02'])->assertForbidden();
});

it('o papel Membro não vê o Financeiro e cada ação exige a própria permissão', function () {
    $title = payable($this);
    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get('/api/v1/finance/payables')->assertForbidden();
    $member->get('/api/v1/overview')->assertOk()->assertJsonPath('data.finance', null);

    Concerns::role($this->A, 'demo-reader', ['finance.view', 'projects.manage']);
    $reader = new Browser($this);
    $reader->login(Scenario::member($this->A, 'demo-reader')->email)->assertOk();
    $url = "/api/v1/finance/payables/{$title['uuid']}";

    $reader->get($url)->assertOk()->assertJsonPath('data.abilities', ['edit' => false, 'cancel' => false, 'settle' => false, 'reverse' => false]);
    $reader->put($url, ['notes' => 'x'])->assertForbidden();
    $reader->post("{$url}/cancel", ['reason' => 'x'])->assertForbidden();
    $reader->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '1'])->assertForbidden();
    $reader->post('/api/v1/finance/accounts', ['company_uuid' => $this->co, 'name' => 'X', 'kind' => 'cash', 'opening_date' => '2026-01-01'])->assertForbidden();
});

it('não deixa outra organização ver nem usar títulos e contas', function () {
    $title = payable($this);
    $other = Scenario::tenant();
    $browser = new Browser($this);
    $browser->login(Scenario::member($other, 'admin')->email)->assertOk();

    $browser->get("/api/v1/finance/payables/{$title['uuid']}")->assertNotFound();
    $browser->get('/api/v1/finance/payables')->assertOk()->assertJsonCount(0, 'data');
    $browser->get('/api/v1/finance/accounts')->assertOk()->assertJsonCount(0, 'data');
    $browser->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier,
        'description' => 'DEMO', 'amount' => '1', 'due_date' => '2026-12-10'])->assertStatus(422);
});

it('impostos retidos reduzem o que falta pagar; os não retidos ficam só como informação', function () {
    $t = payable($this, ['amount' => '1000.00', 'taxes' => [
        ['key' => 'iss', 'percent' => '4', 'retain' => true],
        ['key' => 'pis', 'percent' => '1.5', 'retain' => true],
        ['key' => 'inss', 'percent' => '11', 'retain' => false],
        ['key' => 'csll', 'percent' => '0'],
    ]]);

    expect($t['retention_total'])->toBe('55.00')->and($t['balance'])->toBe('945.00')->and($t['taxes'])->toHaveCount(3)
        ->and($t['taxes'][0])->toMatchArray(['key' => 'iss', 'percent' => '4.00', 'retain' => true, 'value' => '40.00']);

    // o resumo e a baixa usam o líquido
    $this->b->get('/api/v1/finance/summary')->assertOk()->assertJsonPath('data.payables.open.value', '945.00');
    $this->b->post("/api/v1/finance/payables/{$t['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '945.01'])->assertUnprocessable();
    $this->b->post("/api/v1/finance/payables/{$t['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '945.00'])->assertCreated();
    $this->b->get("/api/v1/finance/payables/{$t['uuid']}")->assertJsonPath('data.status', 'paid')->assertJsonPath('data.balance', '0.00');
});

it('recalcula a retenção ao mudar o valor, divide por parcela e rejeita retenção maior que o valor', function () {
    $t = payable($this, ['amount' => '100.00', 'installments' => 2, 'taxes' => [['key' => 'iss', 'percent' => '10', 'retain' => true]]]);
    expect($t['retention_total'])->toBe('5.00');

    $edited = $this->b->put("/api/v1/finance/payables/{$t['uuid']}", ['amount' => '200.00'])->assertOk()->json('data');
    expect($edited['retention_total'])->toBe('20.00')->and($edited['balance'])->toBe('180.00');

    $cleared = $this->b->put("/api/v1/finance/payables/{$t['uuid']}", ['taxes' => null])->assertOk()->json('data');
    expect($cleared['retention_total'])->toBe('0.00')->and($cleared['taxes'])->toBeNull();

    $this->b->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'description' => 'DEMO', 'amount' => '100.00',
        'due_date' => '2026-12-10', 'taxes' => [['key' => 'iss', 'percent' => '60', 'retain' => true], ['key' => 'pis', 'percent' => '50', 'retain' => true]]])->assertUnprocessable();
    $this->b->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'description' => 'DEMO', 'amount' => '100.00',
        'due_date' => '2026-12-10', 'taxes' => [['key' => 'xpto', 'percent' => '1']]])->assertUnprocessable();
});

it('imposto retido também vale nas contas a receber', function () {
    $r = $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer, 'description' => 'DEMO Medição',
        'amount' => '10000.00', 'due_date' => '2026-12-17', 'taxes' => [['key' => 'iss', 'percent' => '4', 'retain' => true]]])->assertCreated()->json('data');
    expect($r['retention_total'])->toBe('400.00')->and($r['balance'])->toBe('9600.00');
});

it('grava para onde o pagamento foi (conta ou PIX do fornecedor) e mantém o texto no estorno', function () {
    $t = payable($this);
    $url = "/api/v1/finance/payables/{$t['uuid']}/settlements";
    $destination = 'Banco do Brasil · ag. 001 · conta 10391-3 · PIX (phone): 47992073875';

    $res = $this->b->post($url, ['account_uuid' => $this->account, 'amount' => '100.00', 'destination' => $destination])->assertCreated()
        ->assertJsonPath('data.transactions.0.destination', $destination);
    $tx = $res->json('data.transactions.0.uuid');

    $this->b->post("/api/v1/finance/transactions/{$tx}/reversal", ['reason' => 'DEMO'])->assertCreated();
    $this->b->get("/api/v1/finance/payables/{$t['uuid']}")->assertJsonPath('data.transactions.1.destination', $destination);
});

it('lista a pagar e a receber juntos, filtra por categoria e totaliza o que foi filtrado', function () {
    $category = $this->b->post('/api/v1/finance/categories', ['name' => 'DEMO Materiais', 'kind' => 'expense'])->assertCreated()->json('data.uuid');
    $paid = payable($this, ['amount' => '100.00', 'category_uuid' => $category]);
    $this->b->post("/api/v1/finance/payables/{$paid['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00', 'method' => 'pix'])->assertCreated();
    payable($this, ['amount' => '50.00']);
    $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer,
        'description' => 'DEMO Medição', 'amount' => '500.00', 'due_date' => '2026-12-10'])->assertCreated();

    $this->b->get('/api/v1/finance/entries')->assertOk()->assertJsonPath('meta.total', 3)
        ->assertJsonPath('totals.expense_open', '110.00')
        ->assertJsonPath('totals.expense_confirmed', '40.00')
        ->assertJsonPath('totals.income_open', '500.00')
        ->assertJsonPath('totals.result', '-40.00');
    $this->b->get("/api/v1/finance/entries?category_uuids={$category}")->assertJsonPath('meta.total', 1)
        ->assertJsonPath('totals.expense_total', '100.00')
        ->assertJsonPath('by_category.0.name', 'DEMO Materiais');
    $this->b->get('/api/v1/finance/entries?category_uuids=none&direction=payables')->assertJsonPath('totals.expense_total', '50.00');
    $this->b->get('/api/v1/finance/entries?method=pix')->assertJsonPath('meta.total', 1);
    $this->b->get('/api/v1/finance/entries?method=cash')->assertJsonPath('meta.total', 0);
});

it('traz o saldo anterior, o saldo acumulado e filtra pela data escolhida', function () {
    payable($this, ['amount' => '30.00', 'due_date' => '2026-11-30']);
    $paid = payable($this, ['amount' => '100.00', 'due_date' => '2026-12-10', 'issue_date' => '2026-11-01']);
    $this->b->post("/api/v1/finance/payables/{$paid['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '100.00', 'occurred_on' => '2026-12-02'])->assertCreated();

    $this->b->get('/api/v1/finance/entries?from=2026-12-01&to=2026-12-31')->assertOk()
        ->assertJsonPath('previous_balance', '-30.00')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.running_balance', '-130.00');
    $this->b->get('/api/v1/finance/entries?date_by=competence&from=2026-11-01&to=2026-11-30')
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.entry_date', '2026-11-01');
    $this->b->get('/api/v1/finance/entries?date_by=confirmation')
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.entry_date', '2026-12-02');
});

it('apura o resultado por competência e por caixa, separando o que não é de obra', function () {
    $paid = payable($this, ['amount' => '100.00', 'issue_date' => '2026-11-01', 'due_date' => '2026-12-10']);
    $this->b->post("/api/v1/finance/payables/{$paid['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00', 'occurred_on' => '2026-12-02'])->assertCreated();
    $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer,
        'description' => 'DEMO Medição', 'amount' => '500.00', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-10'])->assertCreated();

    $this->b->get('/api/v1/finance/reports/result?from=2026-11&to=2026-12&view=project')->assertOk()
        ->assertJsonPath('data.total.expense_total.values', ['40.00', '0.00']) // só o confirmado
        ->assertJsonPath('data.total.income_total.values', ['0.00', '0.00'])
        ->assertJsonPath('data.total.result.total', '-40.00')
        ->assertJsonPath('data.groups.0.name', 'Sem obra (administrativo)');
    $this->b->get('/api/v1/finance/reports/result?from=2026-11&to=2026-12&basis=cash')->assertOk()
        ->assertJsonPath('data.total.expense_total.values', ['0.00', '40.00'])
        ->assertJsonPath('data.total.result.total', '-40.00');
    $this->b->get('/api/v1/finance/reports/result?from=2024-01&to=2026-12')->assertUnprocessable();
});

it('monta o fluxo de caixa com saldo, realizado e previsto', function () {
    $paid = payable($this, ['amount' => '100.00', 'due_date' => '2026-12-10']);
    $this->b->post("/api/v1/finance/payables/{$paid['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00', 'occurred_on' => '2026-12-02'])->assertCreated();

    $this->b->get('/api/v1/finance/reports/cash-flow?from=2026-12&to=2026-12')->assertOk()
        ->assertJsonPath('data.tables.0.rows.0.cells.0', '1000.00') // saldo inicial
        ->assertJsonPath('data.tables.0.rows.2.cells.0', '40.00') // saídas realizadas
        ->assertJsonPath('data.tables.0.rows.4.cells.0', '60.00') // saídas previstas
        ->assertJsonPath('data.tables.0.rows.5.cells.0', '900.00'); // saldo final
});

it('separa as contas vencidas por faixa de atraso', function () {
    payable($this, ['amount' => '10.00', 'due_date' => '2026-12-01']);
    payable($this, ['amount' => '20.00', 'due_date' => '2026-10-20']);
    payable($this, ['amount' => '30.00', 'due_date' => '2026-09-01']);
    payable($this, ['amount' => '40.00', 'due_date' => '2026-12-20']); // a vencer: fora

    $this->b->get('/api/v1/finance/reports/overdue')->assertOk()
        ->assertJsonPath('data.tables.0.title', 'A pagar — Geral')
        ->assertJsonPath('data.tables.0.rows.0.cells', ['10.00', '20.00', '30.00', '60.00']);
});

it('compara o custo do orçamento aprovado da obra com o que foi lançado', function () {
    $project = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $budget = $this->b->post('/api/v1/budgets', ['company_uuid' => $this->co, 'project_uuid' => $project, 'title' => 'DEMO Orçamento', 'mode' => 'manual'])->assertCreated()->json('data.uuid');
    $version = "/api/v1/budgets/{$budget}/versions/1";
    $group = $this->b->post("{$version}/groups", ['code' => '1', 'name' => 'DEMO Etapa'])->assertCreated()->json('data.id');
    $this->b->post("{$version}/items", ['group_id' => $group, 'code' => '1.1', 'description' => 'DEMO Item', 'unit_code' => 'VB', 'quantity' => '1', 'unit_cost' => '1000.00'])->assertCreated();
    payable($this, ['amount' => '250.00', 'project_uuid' => $project]);

    // orçamento em rascunho não conta
    $this->b->get('/api/v1/finance/reports/budget')->assertOk()->assertJsonPath('data.tables.0.rows.0.cells.0', null);
    $this->b->post("/api/v1/budgets/{$budget}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/budgets/{$budget}/workflow/approve")->assertOk();
    $this->b->get('/api/v1/finance/reports/budget')->assertOk()
        ->assertJsonPath('data.tables.0.rows.0.cells', ['1000.00', '250.00', '0.00', '750.00', '25,0%']);
});

it('monta o relatório personalizado com grupos, impostos, resultado e o que ficou de fora', function () {
    $category = $this->b->post('/api/v1/finance/categories', ['name' => 'DEMO Obras', 'kind' => 'income'])->assertCreated()->json('data.uuid');
    $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer, 'description' => 'DEMO Medição',
        'amount' => '1000.00', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-10', 'category_uuid' => $category,
        'taxes' => [['key' => 'iss', 'percent' => '5', 'retain' => true], ['key' => 'pis', 'percent' => '1', 'retain' => false]]])->assertCreated();
    $expense = payable($this, ['amount' => '200.00', 'issue_date' => '2026-12-01'])['uuid'];
    $title = $this->b->get('/api/v1/finance/receivables')->json('data.0.uuid');
    $settle = fn (string $url, string $amount) => $this->b->post("/api/v1/finance/{$url}/settlements",
        ['account_uuid' => $this->account, 'amount' => $amount, 'occurred_on' => '2026-12-02'])->assertCreated();

    $group = fn (string $name, array $extra = []) => ['name' => $name, 'kind' => 'sum', 'categories' => [], 'taxes' => [], 'children' => [], ...$extra];
    $body = ['name' => 'DEMO DRE', 'income_tax' => 'detail', 'expense_tax' => 'gross', 'structure' => [
        $group('Receita bruta', ['categories' => [$category]]),
        $group('Deduções', ['taxes' => ['retained:iss', 'due:pis']]),
        $group('Receita líquida', ['kind' => 'result']),
    ]];
    $this->b->post('/api/v1/finance/report-layouts', [...$body, 'structure' => [$group('X', ['taxes' => ['retained:xyz']])]])->assertUnprocessable();
    $layout = $this->b->post('/api/v1/finance/report-layouts', $body)->assertCreated()->json('data.uuid');

    // nada confirmado não aparece; metade confirmada entra pela metade
    $url = "/api/v1/finance/reports/custom?layout={$layout}&from=2026-12&to=2026-12";
    $this->b->get($url)->assertOk()->assertJsonPath('data.tables.0.rows.0.cells.1', '0.00');
    $settle("receivables/{$title}", '475.00');
    $this->b->get($url)->assertJsonPath('data.tables.0.rows.0.cells.1', '500.00');
    $settle("receivables/{$title}", '475.00');
    $settle("payables/{$expense}", '200.00');

    $rows = collect($this->b->get("/api/v1/finance/reports/custom?layout={$layout}&from=2026-12&to=2026-12")->assertOk()->json('data.tables.0.rows'))
        ->mapWithKeys(fn (array $r) => [$r['label'] => $r['cells'][1]]);
    expect($rows['(=) Receita bruta'])->toBe('1000.00')
        ->and($rows['(=) Deduções'])->toBe('-60.00')
        ->and($rows['(=) Receita líquida'])->toBe('940.00')
        ->and($rows['(+) DEMO Obras'])->toBe('1000.00')
        ->and($rows['Fora do relatório (inclua nos grupos)'])->toBe('-200.00');
    $this->b->get("/api/v1/finance/reports/custom?layout={$layout}&from=2026-10&to=2026-12&group_by=quarter")
        ->assertJsonPath('data.tables.0.columns', ['4º tri/2026', 'Total']);

    $this->b->put("/api/v1/finance/report-layouts/{$layout}", [...$body, 'income_tax' => 'net'])->assertOk();
    $this->b->get("/api/v1/finance/reports/custom?layout={$layout}&from=2026-12&to=2026-12")
        ->assertJsonPath('data.tables.0.rows.0.cells.1', '950.00');
    // pela confirmação conta a data da baixa; por dia, uma coluna por dia
    $this->b->get("{$url}&date_by=confirmation")->assertJsonPath('data.tables.0.rows.0.cells.1', '950.00');
    $this->b->get("{$url}&date_by=due&group_by=day")->assertOk()->assertJsonPath('data.tables.0.columns.9', '10/12/2026')
        ->assertJsonPath('data.tables.0.rows.0.cells.9', '950.00');
    $this->b->get("/api/v1/finance/reports/custom?layout={$layout}&from=2026-01&to=2026-12&group_by=day")->assertUnprocessable();

    $this->b->delete("/api/v1/finance/report-layouts/{$layout}")->assertNoContent();
});

it('cria subcategorias até três níveis e soma na categoria acima', function () {
    $create = fn (array $body) => $this->b->post('/api/v1/finance/categories', $body);
    $materials = $create(['name' => 'DEMO Materiais', 'kind' => 'expense'])->assertCreated()->json('data.uuid');
    $cement = $create(['name' => 'DEMO Cimento', 'kind' => 'expense', 'parent_uuid' => $materials])->assertCreated()->assertJsonPath('data.parent_uuid', $materials)->json('data.uuid');
    $bag = $create(['name' => 'DEMO Saco', 'kind' => 'expense', 'parent_uuid' => $cement])->assertCreated()->json('data.uuid');
    $create(['name' => 'DEMO Quarto nível', 'kind' => 'expense', 'parent_uuid' => $bag])->assertUnprocessable();
    $create(['name' => 'DEMO Receita', 'kind' => 'income', 'parent_uuid' => $materials])->assertUnprocessable();

    $paid = payable($this, ['amount' => '100.00', 'category_uuid' => $bag])['uuid'];
    $this->b->post("/api/v1/finance/payables/{$paid}/settlements", ['account_uuid' => $this->account, 'amount' => '100.00', 'occurred_on' => '2026-12-02'])->assertCreated();
    $this->b->get("/api/v1/finance/entries?category_uuids={$materials}")->assertJsonPath('meta.total', 1);

    $layout = $this->b->post('/api/v1/finance/report-layouts', ['name' => 'DEMO', 'income_tax' => 'net', 'expense_tax' => 'gross', 'structure' => [
        ['name' => 'Custos', 'kind' => 'sum', 'categories' => [$materials], 'taxes' => [], 'children' => []],
    ]])->assertCreated()->json('data.uuid');
    $this->b->get("/api/v1/finance/reports/custom?layout={$layout}&from=2026-12&to=2026-12&date_by=confirmation")
        ->assertJsonPath('data.tables.0.rows.0.cells.1', '-100.00')->assertJsonCount(2, 'data.tables.0.rows');
});

it('escolhe a agência por UF, município e banco e guarda na conta', function () {
    $this->artisan('viaobras:load-bank-branches')->assertSuccessful();

    $city = $this->b->get('/api/v1/finance/banks/cities?state=DF')->assertOk()->json('data.0');
    $bank = $this->b->get("/api/v1/finance/banks?state=DF&city={$city}")->assertOk()->json('data.0.code');
    $branch = $this->b->get("/api/v1/finance/bank-branches?state=DF&city={$city}&bank_code={$bank}")->assertOk()->json('data.0');

    $this->b->put("/api/v1/finance/accounts/{$this->account}", ['bank_branch_cnpj' => $branch['cnpj'], 'account_number' => '1234-5'])
        ->assertOk()->assertJsonPath('data.branch.cnpj', $branch['cnpj'])->assertJsonPath('data.account_number', '1234-5');
    $this->b->put("/api/v1/finance/accounts/{$this->account}", ['bank_branch_cnpj' => '00000000000000'])->assertUnprocessable();
});

function ofx(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('extrato.ofx', implode("\n", [
        'OFXHEADER:100', '<OFX><BANKTRANLIST><DTSTART>20261101120000[-3:BRT]<DTEND>20261202',
        '<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261202<TRNAMT>-100,00<FITID>A1<MEMO>DEMO Boleto', '</STMTTRN>',
        '<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20261201<TRNAMT>500.00<FITID>A2<MEMO>DEMO Transferencia',
        '<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261130<TRNAMT>-7.50<FITID>A3<MEMO>DEMO Tarifa', '</BANKTRANLIST></OFX>',
    ]));
}

it('concilia o extrato OFX com baixas e títulos em aberto, sem repetir a importação', function () {
    $paid = payable($this, ['amount' => '100.00', 'due_date' => '2026-12-02'])['uuid'];
    $this->b->post("/api/v1/finance/payables/{$paid}/settlements", ['account_uuid' => $this->account, 'amount' => '100.00', 'occurred_on' => '2026-12-02'])->assertCreated();
    $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer,
        'description' => 'DEMO Medição', 'amount' => '500.00', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-01'])->assertCreated();

    $statement = $this->b->post('/api/v1/finance/statements', ['account_uuid' => $this->account, 'file' => ofx()])->assertCreated()
        ->assertJsonPath('data.period_start', '2026-11-01')->assertJsonPath('data.period_end', '2026-12-02')
        ->assertJsonPath('data.pending', 3)->json('data.uuid');
    $this->b->post('/api/v1/finance/statements', ['account_uuid' => $this->account, 'file' => ofx()])->assertUnprocessable();

    $url = "/api/v1/finance/statements/{$statement}";
    $this->b->get("{$url}?same_date=1")->assertOk()->assertJsonCount(1, 'data.lines.0.candidates')
        ->assertJsonPath('data.lines.1.candidates.0.transaction_uuid', null)->assertJsonCount(0, 'data.lines.2.candidates');
    $this->b->post("{$url}/reconcile-all")->assertOk()->assertJsonPath('data.reconciled', 2);
    $this->b->get($url)->assertJsonPath('data.pending', 1)->assertJsonPath('data.lines.1.reconciled.description', 'DEMO Medição');
    // o título em aberto foi confirmado pela data do extrato
    $this->b->get('/api/v1/finance/receivables')->assertJsonPath('data.0.status', 'paid');

    $line = $this->b->get($url)->json('data.lines.0.uuid');
    $this->b->delete("{$url}/lines/{$line}/reconcile")->assertNoContent();
    $this->b->delete($url)->assertUnprocessable();
    $transaction = $this->b->get($url)->json('data.lines.0.candidates.0.transaction_uuid');
    $this->b->post("{$url}/lines/{$line}/reconcile", ['transaction_uuid' => $transaction])->assertNoContent();

    $this->b->post("{$url}/finish")->assertNoContent();
    $this->b->delete("{$url}/lines/{$line}/reconcile")->assertUnprocessable();
});

it('guarda a etapa só quando é da obra do lançamento', function () {
    $this->b->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier,
        'description' => 'DEMO', 'amount' => '10.00', 'due_date' => '2026-12-10', 'stage' => 'plan:999999'])->assertUnprocessable();
});

it('traz o modelo padrão pronto, completo com as categorias novas e sem exclusão', function () {
    $standard = fn () => collect($this->b->get('/api/v1/finance/report-layouts')->assertOk()->json('data'))->firstWhere('standard', true);
    expect($standard()['structure'])->toHaveCount(11);

    $category = $this->b->post('/api/v1/finance/categories', ['name' => 'DEMO Diversos', 'kind' => 'expense'])->assertCreated()->json('data.uuid');
    expect($standard()['structure'][5]['categories'])->toBe([$category]);

    $this->b->delete("/api/v1/finance/report-layouts/{$standard()['uuid']}")->assertUnprocessable();
});

it('lê o OFX no formato do Money, com cabeçalho, acentos antigos e o período do extrato', function () {
    $ofx = implode("\r\n", [
        'OFXHEADER:100', 'DATA:OFXSGML', 'VERSION:102', 'ENCODING:USASCII', 'CHARSET:1252', '', '<OFX>', '<BANKMSGSRSV1><STMTTRNRS><STMTRS>',
        '<CURDEF>BRL</CURDEF>', '<BANKTRANLIST>', '    <DTSTART>20220601</DTSTART>', '    <DTEND>20221231</DTEND>',
        '    <STMTTRN>', '        <TRNTYPE>CREDIT</TRNTYPE>', '        <DTPOSTED>20220703</DTPOSTED>', '        <TRNAMT>5.00</TRNAMT>',
        '        <FITID>202207030771</FITID>', '        <MEMO>'.mb_convert_encoding('DEMO Fabrício', 'Windows-1252', 'UTF-8').'</MEMO>', '    </STMTTRN>',
        '</BANKTRANLIST>', '<LEDGERBAL><BALAMT>0</BALAMT></LEDGERBAL>', '</STMTRS></STMTTRNRS></BANKMSGSRSV1>', '</OFX>',
    ]);

    expect(app(OfxParser::class)->parse($ofx))->toBe(['account' => '', 'start' => '2022-06-01', 'end' => '2022-12-31', 'lines' => [
        ['fitid' => '202207030771', 'posted_on' => '2022-07-03', 'amount' => '5.00', 'description' => 'DEMO Fabrício'],
    ]]);
});

it('reconhece a conta do extrato e avisa quando é outra', function (string $registered, bool $same) {
    expect(app(OfxParser::class)->sameAccount($registered, '0009/83145562'))->toBe($same);
})->with([['8314556-2', true], ['83145562', true], ['83145562-0', true], ['', true], ['12345-6', false]]);

it('gera o Excel do relatório com valores numéricos e sem virar fórmula', function () {
    $this->b->get('/api/v1/finance/reports/header')->assertOk()->assertJsonPath('data.name', 'DEMO Construtora')
        ->assertJsonPath('data.lines.0', 'CNPJ 11.222.333/0001-81')
        ->assertJsonPath('data.issued', "Gerado por {$this->admin->name} em 03/12/2026 às 09:00");

    $response = $this->b->post('/api/v1/finance/reports/xlsx', ['title' => 'DEMO DRE', 'details' => ['Período: 12/2026'], 'tables' => [
        ['title' => 'Geral', 'columns' => ['12/2026'], 'rows' => [['label' => '=1+1', 'cells' => ['-100.50'], 'strong' => true]]],
    ]])->assertOk()->assertDownload('relatorio-viaobras.xlsx');

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    expect($xml)->toContain('<v>-100.5</v>')->not->toContain('<f>');
});

it('transferência entre contas move o saldo sem ser receita nem despesa e pode ser cancelada', function () {
    $cash = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $this->co, 'name' => 'DEMO Caixa', 'kind' => 'cash',
        'opening_balance' => '50.00', 'opening_date' => '2026-01-01'])->assertCreated()->json('data.uuid');
    $balances = fn () => collect($this->b->get('/api/v1/finance/accounts')->assertOk()->json('data'))->pluck('balance', 'name')->all();

    $transfer = $this->b->post('/api/v1/finance/transfers', ['from_account_uuid' => $this->account, 'to_account_uuid' => $cash, 'amount' => '300.25',
        'description' => 'DEMO reforço do caixa'])->assertCreated()->assertJsonPath('data.amount', '300.25')->assertJsonPath('data.canceled', false)->json('data');
    expect($balances())->toBe(['DEMO Banco' => '699.75', 'DEMO Caixa' => '350.25']);
    $this->b->get('/api/v1/finance/summary')->assertJsonPath('data.balance', '1050.00'); // soma das contas não muda
    $this->b->get('/api/v1/finance/transfers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.from_account.name', 'DEMO Banco');
    $this->b->get('/api/v1/finance/transactions')->assertOk()->assertJsonCount(0, 'data');

    $this->b->post("/api/v1/finance/transfers/{$transfer['uuid']}/cancel", [])->assertUnprocessable();
    $this->b->post("/api/v1/finance/transfers/{$transfer['uuid']}/cancel", ['reason' => 'DEMO lançada por engano'])->assertOk()->assertJsonPath('data.canceled', true);
    expect($balances())->toBe(['DEMO Banco' => '1000.00', 'DEMO Caixa' => '50.00']);
    $this->b->post("/api/v1/finance/transfers/{$transfer['uuid']}/cancel", ['reason' => 'de novo'])->assertUnprocessable();

    expect(AuditLog::query()->whereIn('event', [AuditEvent::FINANCE_TRANSFERRED, AuditEvent::FINANCE_TRANSFER_CANCELED])->orderBy('id')->pluck('event')->all())
        ->toBe([AuditEvent::FINANCE_TRANSFERRED, AuditEvent::FINANCE_TRANSFER_CANCELED]);
});

it('transferência: contas diferentes, da mesma empresa, ativas, sem data futura; exige finance.pay e ver todas as obras', function () {
    $other = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra', 'document_number' => '11444777000161'])->json('data.uuid');
    $foreign = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $other, 'name' => 'DEMO Outra empresa', 'kind' => 'bank', 'opening_date' => '2026-01-01'])->json('data.uuid');
    $own = $this->b->post('/api/v1/finance/accounts', ['company_uuid' => $this->co, 'name' => 'DEMO Segunda', 'kind' => 'cash', 'opening_date' => '2026-01-01'])->json('data.uuid');
    $url = '/api/v1/finance/transfers';

    $this->b->post($url, ['from_account_uuid' => $this->account, 'to_account_uuid' => $this->account, 'amount' => '10'])->assertUnprocessable();
    $this->b->post($url, ['from_account_uuid' => $this->account, 'to_account_uuid' => $foreign, 'amount' => '10'])->assertUnprocessable();
    $this->b->post($url, ['from_account_uuid' => $this->account, 'to_account_uuid' => $own, 'amount' => '0'])->assertUnprocessable();
    $this->b->post($url, ['from_account_uuid' => $this->account, 'to_account_uuid' => $own, 'amount' => '10', 'occurred_on' => '2026-12-04'])->assertUnprocessable();

    Concerns::role($this->A, 'demo-leitor', ['finance.view', 'finance.all']);
    Concerns::role($this->A, 'demo-sem-todas', ['finance.view', 'finance.pay', 'projects.view']);
    foreach (['demo-leitor' => 403, 'demo-sem-todas' => 403] as $role => $status) {
        $browser = new Browser($this);
        $browser->login(Scenario::member($this->A, $role)->email)->assertOk();
        $browser->post($url, ['from_account_uuid' => $this->account, 'to_account_uuid' => $own, 'amount' => '10'])->assertStatus($status);
    }
    $reader = new Browser($this);
    $reader->login(Scenario::member($this->A, 'demo-leitor')->email)->assertOk();
    $reader->get($url)->assertOk();
});

it('anexos do título (boleto, nota) seguem o acesso ao título; anexar exige finance.manage', function () {
    $title = payable($this, ['description' => 'DEMO com anexo']);
    $doc = $this->b->post('/api/v1/documents', ['title' => 'DEMO Boleto'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/documents/{$doc}/links", ['linkable_type' => 'account_payable', 'linkable_key' => $title['uuid']])->assertCreated();
    $this->b->get("/api/v1/documents?linkable_type=account_payable&linkable_key={$title['uuid']}")->assertOk()->assertJsonPath('meta.total', 1);

    // quem não vê o Financeiro não enxerga os anexos nem anexa
    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get("/api/v1/documents?linkable_type=account_payable&linkable_key={$title['uuid']}")->assertOk()->assertJsonPath('meta.total', 0);

    // consulta (finance.view) vê, mas não anexa
    Concerns::role($this->A, 'demo-consulta-fin', ['finance.view', 'finance.all', 'documents.view', 'documents.manage']);
    $reader = new Browser($this);
    $reader->login(Scenario::member($this->A, 'demo-consulta-fin')->email)->assertOk();
    $other = $reader->post('/api/v1/documents', ['title' => 'DEMO Outro'])->assertCreated()->json('data.uuid');
    $reader->post("/api/v1/documents/{$other}/links", ['linkable_type' => 'account_payable', 'linkable_key' => $title['uuid']])->assertNotFound();
});

function centro(object $t, string $code, string $name): string
{
    return $t->b->post('/api/v1/finance/cost-centers', ['code' => $code, 'name' => "DEMO {$name}"])->assertCreated()->json('data.uuid');
}

it('cadastra centros de custo sem repetir o código; só quem gerencia o Financeiro altera; não exclui', function () {
    $adm = centro($this, 'ADM', 'Administração');
    $this->b->post('/api/v1/finance/cost-centers', ['code' => 'ADM', 'name' => 'DEMO outro'])->assertUnprocessable();
    $this->b->post('/api/v1/finance/cost-centers', ['code' => 'com espaço', 'name' => 'DEMO x'])->assertUnprocessable();
    $this->b->put("/api/v1/finance/cost-centers/{$adm}", ['name' => 'DEMO Administração geral', 'status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
    $this->b->get('/api/v1/finance/cost-centers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'ADM');
    $this->b->delete("/api/v1/finance/cost-centers/{$adm}")->assertStatus(405);

    Concerns::role($this->A, 'demo-reader', ['finance.view']);
    $reader = new Browser($this);
    $reader->login(Scenario::member($this->A, 'demo-reader')->email)->assertOk();
    $reader->get('/api/v1/finance/cost-centers')->assertOk();
    $reader->post('/api/v1/finance/cost-centers', ['code' => 'X', 'name' => 'x'])->assertForbidden();

    $other = new Browser($this);
    $other->login(Scenario::member(Scenario::tenant(), 'admin')->email)->assertOk();
    $other->get('/api/v1/finance/cost-centers')->assertOk()->assertJsonCount(0, 'data');
    $other->put("/api/v1/finance/cost-centers/{$adm}", ['name' => 'invasão'])->assertNotFound();
});

it('divide o lançamento entre centros de custo por percentual: soma 100, sem repetir nem usar inativo, igual em cada parcela', function () {
    $adm = centro($this, 'ADM', 'Administração');
    $frota = centro($this, 'FROTA', 'Frota');
    $inativo = centro($this, 'OLD', 'Antigo');
    $this->b->put("/api/v1/finance/cost-centers/{$inativo}", ['status' => 'inactive'])->assertOk();
    $rateio = fn (array $linhas) => ['allocations' => array_map(fn ($u, $p) => ['cost_center_uuid' => $u, 'percent' => $p], array_keys($linhas), $linhas)];

    $base = ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'description' => 'DEMO Combustível', 'amount' => '100.01', 'due_date' => '2026-12-10', 'installments' => 2];
    $this->b->post('/api/v1/finance/payables', [...$base, ...$rateio([$adm => '60', $frota => '30'])])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    $this->b->post('/api/v1/finance/payables', [...$base, ...$rateio([$adm => '100', $inativo => '0.01'])])->assertUnprocessable();
    $this->b->post('/api/v1/finance/payables', [...$base, 'allocations' => [['cost_center_uuid' => $adm, 'percent' => '50'], ['cost_center_uuid' => $adm, 'percent' => '50']]])->assertUnprocessable();
    $this->b->post('/api/v1/finance/payables', [...$base, ...$rateio([$inativo => '100'])])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    expect($this->b->get('/api/v1/finance/payables')->json('data'))->toBe([]); // nada foi gravado

    $first = $this->b->post('/api/v1/finance/payables', [...$base, ...$rateio([$adm => '33.33', $frota => '66.67'])])->assertCreated()->json('data');
    expect($first['allocations'])->toHaveCount(2)->and($first['allocations'][0]['cost_center']['code'])->toBe('ADM');
    $rows = $this->b->get('/api/v1/finance/payables')->json('data');
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        $detail = $this->b->get("/api/v1/finance/payables/{$row['uuid']}")->assertOk()->json('data');
        $soma = array_sum(array_map(fn ($l) => (float) $l['amount'], $detail['allocations']));
        expect(count($detail['allocations']))->toBe(2)->and(round($soma, 2))->toBe((float) $detail['amount']);
    }
});

it('troca e limpa o rateio, audita o antes e o depois, e não mexe em título cancelado', function () {
    $adm = centro($this, 'ADM', 'Administração');
    $frota = centro($this, 'FROTA', 'Frota');
    $title = payable($this);
    $url = "/api/v1/finance/payables/{$title['uuid']}";

    $this->b->put($url, ['allocations' => [['cost_center_uuid' => $adm, 'percent' => '70'], ['cost_center_uuid' => $frota, 'percent' => '30']]])->assertOk()
        ->assertJsonPath('data.allocations.0.amount', '70.00')->assertJsonPath('data.allocations.1.amount', '30.00');
    $this->b->put($url, ['amount' => '200.00'])->assertOk()->assertJsonPath('data.allocations.0.amount', '140.00'); // acompanha o valor
    $this->b->put($url, ['allocations' => []])->assertOk()->assertJsonPath('data.allocations', []);

    $log = app(TenantContext::class)->run($this->A, fn () => AuditLog::query()->where('event', AuditEvent::FINANCE_ALLOCATION_CHANGED)->orderBy('id')->get());
    expect($log)->toHaveCount(2)->and($log[1]->old_values['allocations'])->toHaveCount(2)->and($log[1]->new_values['allocations'])->toBe([]);

    $this->b->put($url, ['allocations' => [['cost_center_uuid' => $adm, 'percent' => '100']]])->assertOk();
    $this->b->post("{$url}/cancel", ['reason' => 'DEMO'])->assertOk();
    $this->b->put($url, ['allocations' => []])->assertUnprocessable();
});

it('filtra e totaliza os lançamentos por centro de custo, dividindo o valor pelo rateio', function () {
    $adm = centro($this, 'ADM', 'Administração');
    $frota = centro($this, 'FROTA', 'Frota');
    $dividido = payable($this, ['amount' => '100.00', 'allocations' => [['cost_center_uuid' => $adm, 'percent' => '25'], ['cost_center_uuid' => $frota, 'percent' => '75']]]);
    $this->b->post("/api/v1/finance/payables/{$dividido['uuid']}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00'])->assertCreated();
    payable($this, ['amount' => '50.00', 'allocations' => [['cost_center_uuid' => $adm, 'percent' => '100']]]);
    payable($this, ['amount' => '10.00']);
    $this->b->post('/api/v1/finance/receivables', ['company_uuid' => $this->co, 'customer_uuid' => $this->customer, 'description' => 'DEMO Medição',
        'amount' => '500.00', 'due_date' => '2026-12-10', 'allocations' => [['cost_center_uuid' => $adm, 'percent' => '100']]])->assertCreated();

    $r = $this->b->get('/api/v1/finance/entries')->assertOk();
    expect(array_column($r->json('by_cost_center'), 'name'))->toBe(['ADM — DEMO Administração', 'FROTA — DEMO Frota', 'Sem centro de custo'])
        ->and(array_column($r->json('by_cost_center'), 'expense'))->toBe(['75.00', '75.00', '10.00'])
        ->and(array_column($r->json('by_cost_center'), 'income'))->toBe(['500.00', '0.00', '0.00']);

    $this->b->get("/api/v1/finance/entries?cost_center_uuids={$frota}")->assertJsonPath('meta.total', 1);
    $this->b->get("/api/v1/finance/entries?cost_center_uuids={$adm}")->assertJsonPath('meta.total', 3);
    $this->b->get('/api/v1/finance/entries?cost_center_uuids=none')->assertJsonPath('meta.total', 1);
});

it('os relatórios gerenciais também saem por centro de custo, dividindo pelo rateio e sem perder centavo', function () {
    $adm = centro($this, 'ADM', 'Administração');
    $frota = centro($this, 'FROTA', 'Frota');
    $dividido = payable($this, ['amount' => '100.01', 'due_date' => '2026-12-01', 'allocations' => [['cost_center_uuid' => $adm, 'percent' => '33.33'], ['cost_center_uuid' => $frota, 'percent' => '66.67']]]);
    payable($this, ['amount' => '10.00', 'due_date' => '2026-12-01']); // sem rateio
    unset($dividido);

    $overdue = $this->b->get('/api/v1/finance/reports/overdue?view=cost_center')->assertOk()->json('data.tables');
    $totals = collect($overdue)->mapWithKeys(fn ($t) => [$t['title'] => end($t['rows'])['cells'][3]])->all();
    expect($totals)->toBe([
        'A pagar — ADM — DEMO Administração' => '33.33',
        'A pagar — FROTA — DEMO Frota' => '66.68',
        'A pagar — Sem centro de custo' => '10.00',
    ]);

    $flow = $this->b->get('/api/v1/finance/reports/cash-flow?from=2026-12&to=2026-12&view=cost_center')->assertOk()->json('data.tables');
    $previstas = collect($flow)->mapWithKeys(fn ($t) => [$t['title'] => collect($t['rows'])->firstWhere('label', 'Saídas previstas (a pagar)')['cells'][1]])->all();
    expect($previstas['ADM — DEMO Administração'])->toBe('33.33')->and($previstas['FROTA — DEMO Frota'])->toBe('66.68')->and($previstas['Total geral'])->toBe('110.01');
});

it('cadastra formas de pagamento de um tipo fixo, sem repetir o nome; só quem gerencia altera; não exclui', function () {
    $pix = $this->b->post('/api/v1/finance/payment-methods', ['name' => 'DEMO PIX Sicredi', 'kind' => 'pix'])->assertCreated()->assertJsonPath('data.kind', 'pix')->json('data.uuid');
    $this->b->post('/api/v1/finance/payment-methods', ['name' => 'DEMO PIX Sicredi', 'kind' => 'boleto'])->assertUnprocessable();
    $this->b->post('/api/v1/finance/payment-methods', ['name' => 'DEMO outra', 'kind' => 'fiado'])->assertUnprocessable();
    $this->b->put("/api/v1/finance/payment-methods/{$pix}", ['name' => 'DEMO PIX Sicredi PJ', 'status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
    $this->b->get('/api/v1/finance/payment-methods')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'DEMO PIX Sicredi PJ');
    $this->b->delete("/api/v1/finance/payment-methods/{$pix}")->assertStatus(405);

    Concerns::role($this->A, 'demo-reader', ['finance.view']);
    $reader = new Browser($this);
    $reader->login(Scenario::member($this->A, 'demo-reader')->email)->assertOk();
    $reader->get('/api/v1/finance/payment-methods')->assertOk();
    $reader->post('/api/v1/finance/payment-methods', ['name' => 'x', 'kind' => 'cash'])->assertForbidden();

    $other = new Browser($this);
    $other->login(Scenario::member(Scenario::tenant(), 'admin')->email)->assertOk();
    $other->get('/api/v1/finance/payment-methods')->assertOk()->assertJsonCount(0, 'data');
    $other->put("/api/v1/finance/payment-methods/{$pix}", ['name' => 'invasão'])->assertNotFound();
});

it('a baixa com forma de pagamento grava o tipo dela; forma inativa ou de outra organização é recusada', function () {
    $boleto = $this->b->post('/api/v1/finance/payment-methods', ['name' => 'DEMO Boleto Itaú', 'kind' => 'boleto'])->assertCreated()->json('data.uuid');
    $velha = $this->b->post('/api/v1/finance/payment-methods', ['name' => 'DEMO Antiga', 'kind' => 'cash'])->assertCreated()->json('data.uuid');
    $this->b->put("/api/v1/finance/payment-methods/{$velha}", ['status' => 'inactive'])->assertOk();
    $title = payable($this, ['amount' => '100.00']);
    $url = "/api/v1/finance/payables/{$title['uuid']}";

    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '10.00', 'payment_method_uuid' => $velha])->assertUnprocessable();
    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '10.00', 'payment_method_uuid' => '00000000-0000-4000-8000-000000000000'])->assertUnprocessable();
    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '40.00', 'method' => 'pix', 'payment_method_uuid' => $boleto])->assertCreated();

    $transaction = $this->b->get($url)->assertOk()->json('data.transactions.0');
    expect($transaction['method'])->toBe('boleto')
        ->and($transaction['payment_method']['name'])->toBe('DEMO Boleto Itaú');
});

it('guarda linha digitável do boleto (só dígitos) e código PIX no lançamento, e deixa mudar depois da baixa', function () {
    $linha = '23793.38128 60000.000003 00000.000400 1 84340000010000';
    $title = payable($this, ['amount' => '100.00', 'boleto_line' => $linha]);
    expect($title['boleto_line'])->toBe(preg_replace('/\D/', '', $linha))->toHaveLength(47);
    $this->b->post('/api/v1/finance/payables', ['company_uuid' => $this->co, 'supplier_uuid' => $this->supplier, 'description' => 'DEMO x',
        'amount' => '10.00', 'due_date' => '2026-12-10', 'boleto_line' => '123'])->assertUnprocessable();

    $url = "/api/v1/finance/payables/{$title['uuid']}";
    $this->b->put($url, ['boleto_line' => $linha, 'pix_code' => '00020126580014br.gov.bcb.pix'])->assertOk()
        ->assertJsonPath('data.boleto_line', preg_replace('/\D/', '', $linha))
        ->assertJsonPath('data.pix_code', '00020126580014br.gov.bcb.pix');
    $this->b->post("{$url}/settlements", ['account_uuid' => $this->account, 'amount' => '10.00'])->assertCreated();
    $this->b->put($url, ['pix_code' => null, 'boleto_line' => null])->assertOk()->assertJsonPath('data.pix_code', null)->assertJsonPath('data.boleto_line', null);
    $this->b->put($url, ['boleto_line' => '12345'])->assertUnprocessable();
});
