<?php

use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Modules\Audit\AuditEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Assinaturas (ASSINATURAS_DASHBOARD_MODELO.md, parte A, etapa 1): só o administrador da plataforma contrata,
 * emite, dá baixa e estorna; valor congelado; nada é duplicado nem apagado; tudo é auditado.
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->travelTo('2026-12-15 12:00:00');

    $this->A = Scenario::tenant();
    $this->A->forceFill(['plan' => 'pro'])->save();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);

    $this->b = new Browser($this);
    $this->b->login($this->root->email)->assertOk();
});

const SUBS = '/api/v1/platform/subscriptions';

const PAYMENT_PROVIDER_EVENTS = [
    AuditEvent::BILLING_PROVIDER_CONFIGURED, AuditEvent::BILLING_PROVIDER_REMOVED, AuditEvent::BILLING_CHARGE_CREATED,
    AuditEvent::BILLING_CHARGE_SENT, AuditEvent::BILLING_PAYMENT_RECEIVED, AuditEvent::BILLING_PAYMENT_DIVERGENT,
];

function contratar($test, array $extra = [], ?Tenant $tenant = null)
{
    return $test->b->post(SUBS, ['organization_uuid' => ($tenant ?? $test->A)->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20', ...$extra]);
}

it('só o administrador da plataforma: o admin da organização e quem não entrou não passam', function () {
    Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $other = new Browser($this);
    $other->login('dono@cliente.test')->assertOk();

    $other->get(SUBS)->assertForbidden();
    $other->post(SUBS, ['organization_uuid' => $this->A->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->assertForbidden();
    $this->getJson(SUBS)->assertUnauthorized();
    expect(Subscription::query()->count())->toBe(0);
});

it('contrata o mensal com o preço da tabela, a implantação e a primeira mensalidade já emitida', function () {
    contratar($this)->assertCreated()
        ->assertJsonPath('data.plan', 'pro')->assertJsonPath('data.amount', '299.00')->assertJsonPath('data.setup_fee', '1199.00')
        ->assertJsonPath('data.due_day', 20)->assertJsonCount(2, 'data.invoices')
        ->assertJsonPath('data.invoices.0.kind', 'setup')->assertJsonPath('data.invoices.0.amount', '1199.00')
        ->assertJsonPath('data.invoices.1.description', 'Mensalidade ViaObras Pro: 12/2026')->assertJsonPath('data.invoices.1.due_on', '2026-12-20')
        ->assertJsonPath('data.open_amount', '1498.00');
});

it('contrata o anual sem implantação, com o preço anual', function () {
    contratar($this, ['cycle' => 'annual'])->assertCreated()
        ->assertJsonPath('data.amount', '2990.00')->assertJsonPath('data.setup_fee', '0.00')
        ->assertJsonCount(1, 'data.invoices')->assertJsonPath('data.invoices.0.description', 'Anuidade ViaObras Pro: 20/12/2026 a 19/12/2027')
        ->assertJsonPath('data.invoices.0.period_end', '2027-12-19');
});

it('a emissão automática é diária, não duplica e emite o que ficou para trás se o agendador parou', function () {
    contratar($this, ['first_due_on' => '2027-01-20'])->assertCreated()->assertJsonCount(1, 'data.invoices');

    $this->travelTo('2027-01-09 12:00:00');
    Artisan::call('viaobras:subscriptions:issue');
    expect(SubscriptionInvoice::query()->count())->toBe(1);

    $this->travelTo('2027-01-10 12:00:00');
    Artisan::call('viaobras:subscriptions:issue');
    Artisan::call('viaobras:subscriptions:issue');
    expect(SubscriptionInvoice::query()->count())->toBe(2)
        ->and(SubscriptionInvoice::query()->where('sequence', 1)->value('issued_by'))->toBeNull();

    // agendador parado por 2 meses: emite as que já entraram na antecedência, uma por período
    $this->travelTo('2027-03-15 12:00:00');
    Artisan::call('viaobras:subscriptions:issue');
    expect(SubscriptionInvoice::query()->where('kind', 'recurring')->orderBy('sequence')->pluck('due_on')->map->toDateString()->all())
        ->toBe(['2027-01-20', '2027-02-20', '2027-03-20']);
});

it('o botão emite agora a próxima cobrança, uma por vez, e nunca a mesma duas vezes', function () {
    $uuid = contratar($this, ['first_due_on' => '2027-06-20'])->assertCreated()->json('data.uuid');

    $this->b->post(SUBS."/{$uuid}/invoices")->assertCreated()->assertJsonCount(2, 'data.invoices')
        ->assertJsonPath('data.invoices.1.due_on', '2027-06-20')->assertJsonPath('data.invoices.1.automatic', false);
    $this->b->post(SUBS."/{$uuid}/invoices")->assertCreated()->assertJsonCount(3, 'data.invoices')
        ->assertJsonPath('data.invoices.2.due_on', '2027-07-20');
});

it('o valor fica congelado: mudar a tabela não altera quem já contratou', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    config(['viaobras.plans.pro.price.monthly' => '999.00']);

    $this->b->post(SUBS."/{$uuid}/invoices")->assertCreated()->assertJsonPath('data.invoices.2.amount', '299.00');
});

it('recusa o que não faz sentido, sem criar nada', function () {
    $semPlano = Tenant::factory()->create();
    contratar($this, [], $semPlano)->assertUnprocessable()->assertJsonPath('error.code', 'subscription_requires_plan');

    $enterprise = Tenant::factory()->create();
    $enterprise->forceFill(['plan' => 'enterprise'])->save();
    contratar($this, [], $enterprise)->assertUnprocessable()->assertJsonPath('error.code', 'amount_required');
    contratar($this, ['amount' => '4500.00'], $enterprise)->assertCreated()->assertJsonPath('data.amount', '4500.00');

    contratar($this, ['first_due_on' => '2026-12-14'])->assertUnprocessable()->assertJsonPath('error.code', 'first_due_in_past');
    contratar($this, ['first_due_on' => '2026-12-29'])->assertUnprocessable()->assertJsonPath('error.code', 'due_day_invalid');
    contratar($this, ['cycle' => 'semanal'])->assertUnprocessable();
    contratar($this, ['amount' => '0'])->assertUnprocessable();
    contratar($this, ['amount' => '10,50'])->assertUnprocessable();
    $this->b->post(SUBS, ['organization_uuid' => '00000000-0000-4000-8000-000000000000', 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->assertNotFound();

    expect(Subscription::query()->count())->toBe(1);
});

it('uma organização só pode ter uma assinatura ativa, mas pode voltar a contratar depois de cancelar', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    contratar($this)->assertConflict()->assertJsonPath('error.code', 'subscription_exists');
    expect(Subscription::query()->count())->toBe(1);

    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => 'Cliente encerrou o contrato'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    contratar($this)->assertCreated();
    expect(Subscription::query()->count())->toBe(2);
});

it('lista as assinaturas, as organizações sem assinatura e os preços da tabela', function () {
    $this->b->get(SUBS)->assertOk()->assertJsonPath('data', [])
        ->assertJsonPath('available_organizations.0.uuid', $this->A->uuid)->assertJsonPath('setup_fee', '1199.00')
        ->assertJsonPath('plans.1.price.monthly', '299.00')->assertJsonPath('plans.3.price', null);

    contratar($this)->assertCreated();
    $this->b->get(SUBS)->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(0, 'available_organizations')
        ->assertJsonPath('data.0.organization.name', $this->A->name)->assertJsonPath('data.0.open_count', 2)
        ->assertJsonPath('data.0.next_due_on', '2026-12-20')->assertJsonPath('data.0.overdue_count', 0);
});

it('mostra o atraso: cobrança vencida e há quantos dias', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    SubscriptionInvoice::query()->update(['due_on' => '2026-12-10']); // vencidas há 5 dias

    $this->b->get(SUBS."/{$uuid}")->assertOk()->assertJsonPath('data.overdue_count', 2)->assertJsonPath('data.oldest_overdue_days', 5)
        ->assertJsonPath('data.invoices.1.situation', 'overdue')->assertJsonPath('data.invoices.1.days_overdue', 5);
});

function cobranca($test, int $sequence = 1): SubscriptionInvoice
{
    return SubscriptionInvoice::query()->where('sequence', $sequence)->firstOrFail();
}

it('dá baixa parcial e depois total; a cobrança só fica paga quando o valor fecha', function () {
    contratar($this)->assertCreated();
    $invoice = cobranca($this);

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '100.00', 'paid_on' => '2026-12-15', 'method' => 'pix', 'note' => 'Sinal'])
        ->assertCreated()->assertJsonPath('data.invoices.1.status', 'pending')
        ->assertJsonPath('data.invoices.1.paid_amount', '100.00')->assertJsonPath('data.invoices.1.open_amount', '199.00');

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '199.01', 'paid_on' => '2026-12-15', 'method' => 'pix'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'payment_exceeds_balance');

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '199.00', 'paid_on' => '2026-12-15', 'method' => 'transfer'])
        ->assertCreated()->assertJsonPath('data.invoices.1.status', 'paid')->assertJsonPath('data.invoices.1.paid_on', '2026-12-15')
        ->assertJsonPath('data.invoices.1.open_amount', '0.00')->assertJsonPath('data.open_amount', '1199.00');

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '1.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])
        ->assertConflict()->assertJsonPath('error.code', 'invoice_not_pending');
    expect(SubscriptionPayment::query()->where('invoice_id', $invoice->id)->count())->toBe(2);
});

it('valida a baixa: valor, data (não pode ser futura) e forma', function () {
    contratar($this)->assertCreated();
    $url = SUBS.'/invoices/'.cobranca($this)->uuid.'/payments';
    $ok = ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'];

    $this->b->post($url, [...$ok, 'amount' => '0'])->assertUnprocessable();
    $this->b->post($url, [...$ok, 'amount' => '29,90'])->assertUnprocessable();
    $this->b->post($url, [...$ok, 'paid_on' => '2026-12-16'])->assertUnprocessable();
    $this->b->post($url, [...$ok, 'method' => 'fiado'])->assertUnprocessable();
    $this->b->post($url, [...$ok, 'note' => str_repeat('x', 301)])->assertUnprocessable();
    expect(SubscriptionPayment::query()->count())->toBe(0);
});

it('estorna a baixa com motivo: a cobrança volta a ficar em aberto e o registro fica', function () {
    contratar($this)->assertCreated();
    $invoice = cobranca($this);
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])
        ->assertCreated()->assertJsonPath('data.invoices.1.status', 'paid');
    $payment = SubscriptionPayment::query()->firstOrFail();

    $this->b->post(SUBS."/payments/{$payment->uuid}/reverse", ['reason' => 'x'])->assertUnprocessable();
    $this->b->post(SUBS."/payments/{$payment->uuid}/reverse", ['reason' => 'Pix devolvido pelo banco'])->assertOk()
        ->assertJsonPath('data.invoices.1.status', 'pending')->assertJsonPath('data.invoices.1.paid_on', null)
        ->assertJsonPath('data.invoices.1.payments.0.reversed', true)->assertJsonPath('data.invoices.1.payments.0.reversal_reason', 'Pix devolvido pelo banco')
        ->assertJsonPath('data.invoices.1.paid_amount', '0.00');

    $this->b->post(SUBS."/payments/{$payment->uuid}/reverse", ['reason' => 'Pix devolvido pelo banco'])->assertConflict()->assertJsonPath('error.code', 'payment_already_reversed');
    expect(SubscriptionPayment::query()->count())->toBe(1);

    // depois do estorno dá para baixar de novo
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'cash'])
        ->assertCreated()->assertJsonPath('data.invoices.1.status', 'paid');
});

it('cancela a cobrança com motivo, mas só se não tiver baixa; cancelada não recebe baixa', function () {
    contratar($this)->assertCreated();
    $invoice = cobranca($this);
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '50.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertConflict()->assertJsonPath('error.code', 'invoice_has_payments');

    $this->b->post(SUBS.'/payments/'.SubscriptionPayment::query()->value('uuid').'/reverse', ['reason' => 'Lançado na cobrança errada'])->assertOk();
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/cancel", ['reason' => 'abc'])->assertUnprocessable();
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertOk()
        ->assertJsonPath('data.invoices.1.status', 'cancelled')->assertJsonPath('data.invoices.1.cancel_reason', 'Emitida errada');

    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertConflict();
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertConflict()->assertJsonPath('error.code', 'invoice_not_pending');
    expect(SubscriptionInvoice::query()->count())->toBe(2);
});

it('cancelar a assinatura encerra as cobranças sem baixa, preserva a que tem baixa e para a emissão', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    $this->b->post(SUBS.'/invoices/'.cobranca($this, 0)->uuid.'/payments', ['amount' => '1199.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();
    $this->b->post(SUBS.'/invoices/'.cobranca($this)->uuid.'/payments', ['amount' => '10.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();

    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => ''])->assertUnprocessable();
    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => 'Cliente encerrou o contrato'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_reason', 'Cliente encerrou o contrato')
        ->assertJsonPath('data.invoices.0.status', 'paid')->assertJsonPath('data.invoices.1.status', 'pending');

    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => 'Cliente encerrou o contrato'])->assertConflict()->assertJsonPath('error.code', 'subscription_not_active');
    $this->b->post(SUBS."/{$uuid}/invoices")->assertConflict()->assertJsonPath('error.code', 'subscription_not_active');

    $this->travelTo('2027-06-01 12:00:00');
    Artisan::call('viaobras:subscriptions:issue');
    expect(SubscriptionInvoice::query()->count())->toBe(2);
});

it('audita cada operação com a organização, sem expor dados de negócio', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    $invoice = cobranca($this);
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix', 'note' => 'Comprovante 123'])->assertCreated();
    $payment = SubscriptionPayment::query()->firstOrFail();
    $this->b->post(SUBS."/payments/{$payment->uuid}/reverse", ['reason' => 'Pix devolvido'])->assertOk();
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertOk();
    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => 'Cliente encerrou'])->assertOk();
    $this->b->delete(SUBS."/{$uuid}", ['reason' => 'Cadastro de teste'])->assertOk();

    $events = AuditLog::query()->whereIn('event', AuditEvent::billing())->get();
    // os eventos do Mercado Pago (credenciais, PIX/link, baixa automática) são cobertos em PlatformPaymentTest
    $manual = array_diff(AuditEvent::billing(), PAYMENT_PROVIDER_EVENTS);
    expect(array_diff($manual, $events->pluck('event')->all()))->toBe([])
        ->and($events->pluck('tenant_id')->unique()->all())->toBe([$this->A->id])
        ->and($events->pluck('user_id')->unique()->all())->toBe([$this->root->id]);
});

it('as organizações não enxergam as cobranças umas das outras: a rota é só da plataforma', function () {
    contratar($this)->assertCreated();
    $B = Scenario::tenant();
    $adminB = Scenario::member($B, 'admin', ['email' => 'dono@b.test']);
    $browser = new Browser($this);
    $browser->login($adminB->email)->assertOk();

    $browser->get(SUBS)->assertForbidden();
    $browser->get(SUBS.'/'.Subscription::query()->value('uuid'))->assertForbidden();
    $browser->post(SUBS.'/invoices/'.cobranca($this)->uuid.'/payments', ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertForbidden();
    expect(SubscriptionPayment::query()->count())->toBe(0);
});

it('exclui só a assinatura cancelada, com motivo: sai da lista, o histórico fica e a organização pode contratar de novo', function () {
    $uuid = contratar($this)->assertCreated()->json('data.uuid');
    $invoice = cobranca($this);
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();

    $this->b->delete(SUBS."/{$uuid}", ['reason' => 'Cadastro de teste'])->assertConflict()->assertJsonPath('error.code', 'subscription_active');
    $this->b->post(SUBS."/{$uuid}/cancel", ['reason' => 'Cliente encerrou o contrato'])->assertOk();
    $this->b->delete(SUBS."/{$uuid}", ['reason' => 'abc'])->assertUnprocessable();
    $this->b->delete(SUBS."/{$uuid}", [])->assertUnprocessable();
    expect(Subscription::query()->count())->toBe(1);

    $this->b->delete(SUBS."/{$uuid}", ['reason' => 'Cadastro de teste'])->assertOk();

    $this->b->get(SUBS)->assertOk()->assertJsonCount(0, 'data');
    $this->b->get(SUBS."/{$uuid}")->assertNotFound();
    $this->b->delete(SUBS."/{$uuid}", ['reason' => 'Cadastro de teste'])->assertNotFound();
    $this->b->post(SUBS."/invoices/{$invoice->uuid}/payments", ['amount' => '1.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertNotFound();
    $this->b->post(SUBS.'/payments/'.SubscriptionPayment::query()->value('uuid').'/reverse', ['reason' => 'Lançado errado'])->assertNotFound();

    // exclusão lógica: cobranças e baixas continuam no banco, e a trilha guarda o motivo
    $row = Subscription::query()->withTrashed()->firstOrFail();
    expect($row->trashed())->toBeTrue()->and($row->delete_reason)->toBe('Cadastro de teste')->and($row->deleted_by)->toBe($this->root->id)
        ->and(SubscriptionInvoice::query()->count())->toBe(2)->and(SubscriptionPayment::query()->count())->toBe(1);

    contratar($this)->assertCreated();
    expect(Subscription::query()->count())->toBe(1);
});
