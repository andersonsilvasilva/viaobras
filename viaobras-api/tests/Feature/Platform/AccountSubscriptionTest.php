<?php

use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Modules\Audit\AuditEvent;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Etapa 3 das assinaturas: aviso de atraso desde o vencimento, organização somente para consulta depois da tolerância
 * (10 dias), liberada assim que paga, e "Minha assinatura" para o administrador da organização.
 */

const ACC = '/api/v1/account/subscription';
const ACC_PLATFORM = '/api/v1/platform/subscriptions';

beforeEach(function () {
    RateLimiter::clear('login');
    Cache::flush();
    Scenario::catalog();
    $this->travelTo('2026-12-15 12:00:00');

    $this->A = Scenario::tenant();
    $this->A->forceFill(['plan' => 'pro', 'email' => 'contato@cliente.test'])->save();
    $this->admin = Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $this->member = Scenario::member($this->A, 'member', ['email' => 'membro@cliente.test']);

    $this->root = Scenario::member(Scenario::tenant(), 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);
    $this->platform = new Browser($this);
    $this->platform->login($this->root->email)->assertOk();
});

/** Contrata para a organização e põe a mensalidade vencida há N dias (simulação sem mexer no relógio da sessão). */
function contratarVencida($test, int $days): SubscriptionInvoice
{
    $test->platform->post(ACC_PLATFORM, ['organization_uuid' => $test->A->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->assertCreated();
    SubscriptionInvoice::query()->where('kind', 'setup')->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Isenta no teste']);
    $invoice = SubscriptionInvoice::query()->where('kind', 'recurring')->firstOrFail();
    $invoice->forceFill(['due_on' => now('America/Sao_Paulo')->subDays($days)->toDateString()])->save();

    return $invoice;
}

function entrar($test, string $email): Browser
{
    $browser = new Browser($test);
    $browser->login($email)->assertOk();

    return $browser;
}

it('organização sem assinatura (como a HighTech) nunca é avisada nem bloqueada', function () {
    $b = entrar($this, 'dono@cliente.test');

    $b->get('/api/v1/auth/me')->assertOk()->assertJsonPath('billing.state', 'ok')->assertJsonPath('billing.overdue_days', 0);
    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertCreated();
    $b->get(ACC)->assertOk()->assertJsonPath('data.subscription', null);
});

it('cobrança em dia ou a vencer não avisa', function () {
    $this->platform->post(ACC_PLATFORM, ['organization_uuid' => $this->A->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->assertCreated();

    entrar($this, 'dono@cliente.test')->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'ok');

    // vence hoje: ainda não está em atraso
    SubscriptionInvoice::query()->update(['due_on' => now('America/Sao_Paulo')->toDateString()]);
    entrar($this, 'dono@cliente.test')->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'ok');
});

it('avisa a partir do dia seguinte ao vencimento e ainda deixa trabalhar até o fim da tolerância', function () {
    contratarVencida($this, 1);
    $b = entrar($this, 'dono@cliente.test');

    $b->get('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('billing.state', 'overdue')->assertJsonPath('billing.overdue_days', 1)
        ->assertJsonPath('billing.last_normal_day', now('America/Sao_Paulo')->subDay()->addDays(10)->toDateString());
    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertCreated();

    // 10 dias de atraso: último dia ainda normal
    SubscriptionInvoice::query()->where('kind', 'recurring')->update(['due_on' => now('America/Sao_Paulo')->subDays(10)->toDateString()]);
    $b->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'overdue')->assertJsonPath('billing.overdue_days', 10);
    $b->post('/api/v1/units', ['code' => 'KG', 'name' => 'quilo'])->assertCreated();
});

it('depois da tolerância a organização fica somente para consulta: lê, mas não grava', function () {
    contratarVencida($this, 11);
    $b = entrar($this, 'dono@cliente.test');

    $b->get('/api/v1/auth/me')->assertOk()->assertJsonPath('billing.state', 'read_only')->assertJsonPath('billing.overdue_days', 11);
    $b->get('/api/v1/units')->assertOk();
    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertForbidden()->assertJsonPath('error.code', 'subscription_overdue');
    $b->put('/api/v1/tenant/settings/qualquer', ['value' => 'x'])->assertForbidden()->assertJsonPath('error.code', 'subscription_overdue');

    // o membro (sem acesso a Minha assinatura) também só consulta
    $m = entrar($this, 'membro@cliente.test');
    $m->get('/api/v1/units')->assertOk();
    $m->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertForbidden();
    $m->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'read_only');
});

it('pagar libera na hora, e outra organização nunca é afetada', function () {
    $invoice = contratarVencida($this, 15);
    $B = Scenario::tenant();
    Scenario::member($B, 'admin', ['email' => 'dono@b.test']);
    $b = entrar($this, 'dono@cliente.test');
    $outra = entrar($this, 'dono@b.test');

    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertForbidden();
    $outra->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertCreated();

    $this->platform->post(ACC_PLATFORM."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();

    $b->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'ok');
    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertCreated();
});

it('estornar a baixa volta a bloquear, e assinatura cancelada não bloqueia', function () {
    $invoice = contratarVencida($this, 15);
    $this->platform->post(ACC_PLATFORM."/invoices/{$invoice->uuid}/payments", ['amount' => '299.00', 'paid_on' => '2026-12-15', 'method' => 'pix'])->assertCreated();
    $b = entrar($this, 'dono@cliente.test');
    $b->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'ok');

    $payment = $invoice->payments()->firstOrFail();
    $this->platform->post(ACC_PLATFORM."/payments/{$payment->uuid}/reverse", ['reason' => 'Pix devolvido'])->assertOk();
    $b->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'read_only');

    $subscription = Subscription::query()->firstOrFail();
    $this->platform->post(ACC_PLATFORM."/{$subscription->uuid}/cancel", ['reason' => 'Cliente encerrou'])->assertOk();
    $b->get('/api/v1/auth/me')->assertJsonPath('billing.state', 'ok');
});

it('Minha assinatura é só do administrador da organização', function () {
    contratarVencida($this, 2);

    entrar($this, 'membro@cliente.test')->get(ACC)->assertForbidden();
    $this->getJson(ACC)->assertUnauthorized();

    $admin = entrar($this, 'dono@cliente.test');
    $admin->get(ACC)->assertOk()
        ->assertJsonPath('data.billing.state', 'overdue')->assertJsonPath('data.subscription.plan', 'pro')->assertJsonPath('data.subscription.amount', '299.00')
        ->assertJsonPath('data.subscription.invoices.0.situation', 'overdue')->assertJsonPath('data.subscription.invoices.0.days_overdue', 2);
});

it('mostra só o que é do cliente: sem taxas, sem motivos internos e sem dados de outra organização', function () {
    $invoice = contratarVencida($this, 2);
    $B = Scenario::tenant();
    $B->forceFill(['plan' => 'pro'])->save();
    Scenario::member($B, 'admin', ['email' => 'dono@b.test']);
    $this->platform->post(ACC_PLATFORM, ['organization_uuid' => $B->uuid, 'cycle' => 'annual', 'first_due_on' => '2026-12-20'])->assertCreated();
    SubscriptionPayment::query()->create(['invoice_id' => $invoice->getKey(), 'organization_id' => $this->A->getKey(), 'amount' => '100.00', 'paid_on' => '2026-12-14', 'method' => 'pix', 'source' => 'mercadopago', 'external_id' => '1', 'fee_amount' => '1.99', 'net_amount' => '98.01']);

    $json = entrar($this, 'dono@cliente.test')->get(ACC)->assertOk();
    $text = $json->getContent();
    expect($text)->not->toContain('fee_amount')->not->toContain('net_amount')->not->toContain('cancel_reason')->not->toContain('organization')
        ->and($json->json('data.subscription.invoices'))->toHaveCount(2)
        ->and($json->json('data.subscription.invoices.0.payments.0.amount'))->toBe('100.00');

    $outro = entrar($this, 'dono@b.test')->get(ACC)->assertOk();
    expect($outro->json('data.subscription.cycle'))->toBe('annual')->and($outro->json('data.subscription.invoices'))->toHaveCount(1);
});

it('a segunda via (PIX e link) funciona mesmo com a organização somente para consulta, e só para a própria cobrança', function () {
    $invoice = contratarVencida($this, 12);
    Http::swap(new Factory);
    Http::fake([
        'api.mercadopago.com/users/me' => Http::response(['id' => 1, 'nickname' => 'VIAOBRAS']),
        'api.mercadopago.com/v1/payments' => Http::response(['id' => 555, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => '00020126PIX', 'qr_code_base64' => 'iVBOR=']]]),
        'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'p1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=p1']),
    ]);
    $this->platform->put(ACC_PLATFORM.'/provider', ['access_token' => 'APP_USR-1234567890-abcdefghijklmnopqrstuvwxyz-98765', 'webhook_secret' => 'segredo-do-aviso-123'])->assertOk();

    $b = entrar($this, 'dono@cliente.test');
    $b->post('/api/v1/units', ['code' => 'M2', 'name' => 'metro quadrado'])->assertForbidden();

    $b->post(ACC."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertCreated()
        ->assertJsonPath('data.subscription.invoices.0.charges.0.qr_code', '00020126PIX');
    $b->post(ACC."/invoices/{$invoice->uuid}/charges", ['kind' => 'link'])->assertCreated();
    $b->get(ACC)->assertJsonCount(2, 'data.subscription.invoices.0.charges');

    $log = AuditLog::query()->where('event', AuditEvent::BILLING_CHARGE_CREATED)->latest('id')->first();
    expect($log->tenant_id)->toBe($this->A->id)->and($log->user_id)->toBe($this->admin->id);

    // cobrança de outra organização: não existe para quem pede
    $B = Scenario::tenant();
    Scenario::member($B, 'admin', ['email' => 'dono@b.test']);
    entrar($this, 'dono@b.test')->post(ACC."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertNotFound();
    entrar($this, 'membro@cliente.test')->post(ACC."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertForbidden();
});

it('PIX ou link vencido não aparece em Minha assinatura', function () {
    $invoice = contratarVencida($this, 2);
    SubscriptionCharge::query()->create(['invoice_id' => $invoice->getKey(), 'organization_id' => $this->A->getKey(), 'kind' => 'pix', 'attempt' => 1, 'amount' => '299.00',
        'status' => 'pending', 'provider_id' => '9', 'qr_code' => 'VELHO', 'expires_at' => now()->subHour()]);

    $response = entrar($this, 'dono@cliente.test')->get(ACC)->assertOk();
    expect($response->json('data.subscription.invoices.0.charges'))->toBe([])->and($response->getContent())->not->toContain('VELHO');
});

it('a rota de Minha assinatura é a única gravável em modo somente consulta', function () {
    $writes = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/account/subscription') && ! in_array('GET', $r->methods(), true));
    expect($writes)->toHaveCount(2);
    foreach ($writes as $route) {
        expect($route->getName())->toStartWith('v1.account.subscription.')->and($route->gatherMiddleware())->toContain('can:tenant.update', 'throttle:10,1');
    }
});
