<?php

use App\Models\AuditLog;
use App\Modules\Audit\AuditEvent;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Fase 5B — medições (FASE5_MODELO.md, D-P51…D-P56). Dados "DEMO"; valores conferidos à mão. */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->cli = $this->b->post('/api/v1/customers', ['company_uuid' => $this->co, 'type' => 'person', 'name' => 'DEMO Cliente'])->json('data.uuid');
    $this->forn = $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Empreiteira'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra'])->assertCreated()->json('data.uuid');
});

/** Contrato ativo, retenção de 5%: 10 m² × 50,00 e 1 VB × 100,01. @return array{0: string, 1: int, 2: int} */
function contratoMedivel(object $t, array $extra = []): array
{
    $c = $t->b->post('/api/v1/contracts', ['project_uuid' => $t->obra, 'kind' => 'customer', 'customer_uuid' => $t->cli,
        'object' => 'DEMO Execução', 'starts_at' => '2026-03-01', 'retention_percent' => '5', ...$extra])->assertCreated()->json('data.uuid');
    $i1 = $t->b->post("/api/v1/contracts/{$c}/items", ['description' => 'DEMO Alvenaria', 'unit_code' => 'm²', 'quantity' => '10', 'unit_price' => '50.00'])->json('data.id');
    $i2 = $t->b->post("/api/v1/contracts/{$c}/items", ['description' => 'DEMO Mobilização', 'unit_code' => 'VB', 'quantity' => '1', 'unit_price' => '100.01'])->json('data.id');
    $t->b->post("/api/v1/contracts/{$c}/workflow/activate", ['signed_at' => '2026-02-20'])->assertOk();

    return [$c, $i1, $i2];
}

/** @param array<int, string> $quantities */
function medir(object $t, string $contract, string $start, string $end, array $quantities): string
{
    $m = $t->b->post("/api/v1/contracts/{$contract}/measurements", ['period_start' => $start, 'period_end' => $end])->assertCreated()->json('data.uuid');
    $t->b->put("/api/v1/measurements/{$m}/items", ['items' => collect($quantities)->map(fn ($q, $id) => ['contract_item_id' => $id, 'quantity' => $q])->values()->all()])->assertOk();

    return $m;
}

function segundoAdmin(object $t): Browser
{
    $browser = new Browser($t);
    $browser->login(Scenario::member($t->A, 'admin')->email)->assertOk();

    return $browser;
}

/** Envia pelo administrador e aprova por outra pessoa. */
function aprovarMedicao(object $t, string $measurement): void
{
    $t->b->post("/api/v1/measurements/{$measurement}/workflow/submit")->assertOk();
    segundoAdmin($t)->post("/api/v1/measurements/{$measurement}/workflow/approve")->assertOk();
}

it('mede com retenção; quem enviou não aprova; aprovada fica imutável e entra no medido do contrato', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '4']);

    $this->b->get("/api/v1/measurements/{$m}")->assertOk()->assertJsonPath('data.number', 1)
        ->assertJsonPath('data.gross_value', '200.00')->assertJsonPath('data.retention_value', '10.00')->assertJsonPath('data.net_value', '190.00')
        ->assertJsonPath('data.items.0.previous', '0.0000')->assertJsonPath('data.items.0.accumulated', '4.0000')
        ->assertJsonPath('data.items.1.period', '0.0000');

    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.abilities.approve', false);
    $this->b->post("/api/v1/measurements/{$m}/workflow/approve")->assertUnprocessable()->assertJsonPath('error.code', 'self_approval');
    $this->b->get('/api/v1/overview')->assertJsonPath('data.measurements.submitted', 1)->assertJsonPath('data.measurements.awaiting_my_approval', 0);
    segundoAdmin($this)->post("/api/v1/measurements/{$m}/workflow/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    $this->b->put("/api/v1/measurements/{$m}/items", ['items' => []])->assertUnprocessable();
    $this->b->put("/api/v1/measurements/{$m}", ['notes' => 'x'])->assertUnprocessable();
    $this->b->post("/api/v1/measurements/{$m}/workflow/cancel", ['reason' => 'x'])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_transition');
    expect(DB::table('measurement_approvals')->value('totals_hash'))->toHaveLength(64);

    $this->b->get("/api/v1/contracts/{$c}")->assertJsonPath('data.measured_value', '200.00');
    $this->b->get('/api/v1/contracts')->assertJsonPath('data.0.measured_value', '200.00');
    $this->b->get("/api/v1/contracts/{$c}/measurements")->assertOk()->assertJsonPath('meta.contract_value', '600.01')
        ->assertJsonPath('meta.measured_value', '200.00')->assertJsonPath('meta.balance', '400.01')->assertJsonPath('meta.abilities.create', true);
});

it('não passa do contratado nem do medido; uma aberta por vez; períodos sem sobreposição; correção negativa', function () {
    [$c, $alv] = contratoMedivel($this);
    $m1 = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '6']);
    $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-04-01', 'period_end' => '2026-04-30'])->assertUnprocessable();
    aprovarMedicao($this, $m1);

    $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-03-31', 'period_end' => '2026-04-30'])->assertUnprocessable();
    $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-04-30', 'period_end' => '2026-04-01'])->assertUnprocessable();
    $m2 = $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-04-01', 'period_end' => '2026-04-30'])
        ->assertCreated()->assertJsonPath('data.number', 2)->assertJsonPath('data.items.0.previous', '6.0000')->json('data.uuid');
    $url = "/api/v1/measurements/{$m2}/items";

    $this->b->put($url, ['items' => [['contract_item_id' => $alv, 'quantity' => '4.0001']]])->assertUnprocessable();
    $this->b->put($url, ['items' => [['contract_item_id' => $alv, 'quantity' => '-7']]])->assertUnprocessable();
    $this->b->put($url, ['items' => [['contract_item_id' => 999999, 'quantity' => '1']]])->assertUnprocessable();
    $this->b->put($url, ['items' => [['contract_item_id' => $alv, 'quantity' => '-2']]])->assertOk()
        ->assertJsonPath('data.gross_value', '-100.00')->assertJsonPath('data.net_value', '-95.00')->assertJsonPath('data.items.0.accumulated', '4.0000');
});

it('as parcelas de um item fecham exatamente o valor dele, sem sobrar centavo', function () {
    [$c, , $mob] = contratoMedivel($this, ['retention_percent' => '0']);
    $values = [];
    foreach ([['03', '0.3333'], ['04', '0.3333'], ['05', '0.3334']] as [$month, $quantity]) {
        $m = medir($this, $c, "2026-{$month}-01", "2026-{$month}-28", [$mob => $quantity]);
        aprovarMedicao($this, $m);
        $values[] = $this->b->get("/api/v1/measurements/{$m}")->json('data.gross_value');
    }

    expect($values)->toBe(['33.33', '33.34', '33.34']); // soma 100,01
});

it('rejeição volta ao rascunho; envio vazio, motivo e contrato fora de "ativo" são barrados', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-03-01', 'period_end' => '2026-03-31'])->json('data.uuid');
    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertUnprocessable()->assertJsonPath('error.code', 'empty_measurement');
    $this->b->put("/api/v1/measurements/{$m}/items", ['items' => [['contract_item_id' => $alv, 'quantity' => '1']]])->assertOk();

    $this->b->post("/api/v1/contracts/{$c}/workflow/suspend", ['reason' => 'DEMO'])->assertOk();
    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
    $this->b->post("/api/v1/contracts/{$c}/workflow/resume")->assertOk();
    $this->b->post("/api/v1/contracts/{$c}/workflow/complete")->assertUnprocessable()->assertJsonPath('error.code', 'pending_measurement');

    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertOk();
    $this->b->post("/api/v1/measurements/{$m}/workflow/reject")->assertUnprocessable()->assertJsonPath('error.code', 'reason_required');
    $this->b->post("/api/v1/measurements/{$m}/workflow/reject", ['reason' => 'DEMO conferir'])->assertOk()->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.history.0.reason', 'DEMO conferir');
    $this->b->post("/api/v1/measurements/{$m}/workflow/reopen")->assertOk()->assertJsonPath('data.status', 'draft');
    $this->b->post("/api/v1/measurements/{$m}/workflow/cancel", ['reason' => 'DEMO'])->assertOk()->assertJsonPath('data.status', 'canceled');
    $this->b->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-03-01', 'period_end' => '2026-03-31'])->assertCreated()->assertJsonPath('data.number', 2);
});

it('contrato medido não é cancelado e aditivo não reduz um item abaixo do medido', function () {
    [$c, $alv] = contratoMedivel($this);
    aprovarMedicao($this, medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '6']));

    $this->b->post("/api/v1/contracts/{$c}/workflow/cancel", ['reason' => 'DEMO'])->assertUnprocessable()->assertJsonPath('error.code', 'measured_contract');
    $this->b->post("/api/v1/contracts/{$c}/addenda", ['kind' => 'scope', 'description' => 'DEMO Redução'])->assertCreated();
    $this->b->post("/api/v1/contracts/{$c}/addenda/1/lines", ['line_type' => 'change', 'contract_item_id' => $alv, 'quantity_delta' => '-5'])->assertCreated();
    $this->b->post("/api/v1/contracts/{$c}/addenda/1/approve", ['signed_at' => '2026-04-01'])->assertUnprocessable()->assertJsonPath('error.code', 'domain_rule');
});

it('leva a medição aprovada ao Financeiro uma vez, pelo valor líquido; título cancelado libera outro', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '4']);
    $this->b->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-20'])->assertUnprocessable(); // rascunho
    aprovarMedicao($this, $m);
    $this->b->get('/api/v1/overview')->assertJsonPath('data.measurements.to_bill', 1);

    $title = $this->b->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-20'])->assertCreated()
        ->assertJsonPath('data.title.direction', 'receivables')->assertJsonPath('data.billed', true)->assertJsonPath('data.abilities.bill', false)->json('data.title.uuid');
    $this->b->get("/api/v1/finance/receivables/{$title}")->assertOk()->assertJsonPath('data.amount', '190.00')->assertJsonPath('data.due_date', '2026-12-20')
        ->assertJsonPath('data.description', 'Medição 1 do contrato CTR-001/2026')->assertJsonPath('data.contract.uuid', $c);
    $this->b->get('/api/v1/overview')->assertJsonPath('data.measurements.to_bill', 0);
    $this->b->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-20'])->assertUnprocessable();

    $this->b->post("/api/v1/finance/receivables/{$title}/cancel", ['reason' => 'DEMO refazer'])->assertOk();
    $this->b->get("/api/v1/measurements/{$m}")->assertJsonPath('data.title', null)->assertJsonPath('data.abilities.bill', true);
    $this->b->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-27'])->assertCreated();

    $events = app(TenantContext::class)->run($this->A, fn () => AuditLog::query()->where('event', 'like', 'measurement.%')->distinct()->pluck('event')->all());
    expect($events)->toEqualCanonicalizing(AuditEvent::measurements());
});

it('contrato com fornecedor gera conta a pagar', function () {
    [$c, $alv] = contratoMedivel($this, ['kind' => 'supplier', 'customer_uuid' => null, 'supplier_uuid' => $this->forn]);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '1']);
    aprovarMedicao($this, $m);

    $this->b->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-20'])->assertCreated()->assertJsonPath('data.title.direction', 'payables');
});

it('exige a permissão de cada ação e o acesso à obra; outra organização não enxerga', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '1']);

    $member = Scenario::member($this->A, 'member'); // member tem measurements.view, sem acesso à obra
    $mb = new Browser($this);
    $mb->login($member->email)->assertOk();
    $mb->get("/api/v1/measurements/{$m}")->assertNotFound();
    $mb->get("/api/v1/contracts/{$c}/measurements")->assertNotFound();

    $this->b->post("/api/v1/projects/{$this->obra}/access", ['user_uuid' => $member->uuid, 'access_level' => 'edit'])->assertOk();
    $mb->get("/api/v1/measurements/{$m}")->assertOk()
        ->assertJsonPath('data.abilities', ['edit' => false, 'submit' => false, 'approve' => false, 'reject' => false, 'reopen' => false, 'cancel' => false, 'bill' => false]);
    $mb->put("/api/v1/measurements/{$m}/items", ['items' => []])->assertForbidden();
    $mb->post("/api/v1/measurements/{$m}/workflow/submit")->assertForbidden();
    $mb->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-04-01', 'period_end' => '2026-04-30'])->assertForbidden();
    $mb->post("/api/v1/measurements/{$m}/title", ['due_date' => '2026-12-20'])->assertForbidden();

    // lançar não dá direito de aprovar
    Concerns::role($this->A, 'demo-medidor', ['measurements.view', 'measurements.manage', 'contracts.view', 'projects.manage']);
    $writer = new Browser($this);
    $writer->login(Scenario::member($this->A, 'demo-medidor')->email)->assertOk();
    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertOk();
    $writer->post("/api/v1/measurements/{$m}/workflow/approve")->assertForbidden();

    $other = new Browser($this);
    $other->login(Scenario::member(Scenario::tenant(), 'admin')->email)->assertOk();
    $other->get("/api/v1/measurements/{$m}")->assertNotFound();
    $other->post("/api/v1/contracts/{$c}/measurements", ['period_start' => '2026-04-01', 'period_end' => '2026-04-30'])->assertNotFound();
});

it('anexos da medição seguem o acesso ao contrato (D-P55)', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '1']);
    $doc = $this->b->post('/api/v1/documents', ['title' => 'DEMO Boletim assinado'])->json('data.uuid');
    $this->b->post("/api/v1/documents/{$doc}/links", ['linkable_type' => 'measurement', 'linkable_key' => $m])->assertCreated();
    $this->b->get("/api/v1/documents?linkable_type=measurement&linkable_key={$m}")->assertOk()->assertJsonPath('meta.total', 1);

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get("/api/v1/documents?linkable_type=measurement&linkable_key={$m}")->assertOk()->assertJsonPath('meta.total', 0);
});

it('avisa quem aprova quando a medição é enviada e quem enviou quando ela é decidida', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '4']);
    $second = segundoAdmin($this);

    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertOk();

    $second->get('/api/v1/notifications')->assertOk()->assertJsonPath('unread_count', 1)
        ->assertJsonPath('data.0.title', 'Medição nº 1 aguardando aprovação')
        ->assertJsonPath('data.0.link', fn ($link) => str_contains($link, "/contratos/{$c}/medicoes/{$m}"));
    $this->b->get('/api/v1/notifications')->assertJsonPath('unread_count', 0); // quem enviou não é avisado

    $second->post("/api/v1/measurements/{$m}/workflow/approve")->assertOk();
    $this->b->get('/api/v1/notifications')->assertJsonPath('unread_count', 1)->assertJsonPath('data.0.title', 'Medição nº 1 aprovada');
});

it('avisa quem enviou quando a medição é reprovada, com o motivo', function () {
    [$c, $alv] = contratoMedivel($this);
    $m = medir($this, $c, '2026-03-01', '2026-03-31', [$alv => '4']);
    $this->b->post("/api/v1/measurements/{$m}/workflow/submit")->assertOk();
    segundoAdmin($this)->post("/api/v1/measurements/{$m}/workflow/reject", ['reason' => 'Quantidade errada'])->assertOk();

    $this->b->get('/api/v1/notifications')->assertJsonPath('data.0.title', 'Medição nº 1 reprovada')
        ->assertJsonPath('data.0.body', fn ($body) => str_contains($body, 'Quantidade errada'));
});
