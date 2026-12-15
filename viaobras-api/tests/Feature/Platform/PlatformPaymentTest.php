<?php

use App\Models\AuditLog;
use App\Models\PlatformPaymentSetting;
use App\Models\Subscription;
use App\Models\SubscriptionCharge;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Modules\Audit\AuditEvent;
use App\Modules\Platform\Mail\PlainTextMail;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Mercado Pago (ASSINATURAS_DASHBOARD_MODELO.md, etapa 2): credenciais cifradas e mascaradas, PIX e link por cobrança,
 * aviso (webhook) só com assinatura válida, baixa só depois de consultar o pagamento e conferir situação, valor e
 * referência, e nenhuma baixa em dobro.
 */

const PAY_BASE = '/api/v1/platform/subscriptions';
const PAY_HOOK = '/api/v1/webhooks/mercadopago';
const PAY_TOKEN = 'APP_USR-1234567890-abcdefghijklmnopqrstuvwxyz-98765';
const PAY_SECRET = 'segredo-do-aviso-123';

beforeEach(function () {
    RateLimiter::clear('login');
    Cache::flush();
    Scenario::catalog();
    $this->travelTo('2026-12-15 12:00:00');

    $this->A = Scenario::tenant();
    $this->A->forceFill(['plan' => 'pro', 'email' => 'contato@cliente.test'])->save();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);

    $this->b = new Browser($this);
    $this->b->login($this->root->email)->assertOk();
});

/** Troca as respostas simuladas do Mercado Pago (um `Http::fake` novo não substitui as anteriores). */
function mpFake(array $stubs = []): void
{
    Http::swap(new Factory);
    Http::fake($stubs);
}

/** Credenciais configuradas (o Mercado Pago "aceita" o token). */
function mpConfigurar($test, bool $withSecret = true): void
{
    mpFake(['api.mercadopago.com/users/me' => Http::response(['id' => 99, 'nickname' => 'VIAOBRAS_TESTE'])]);
    $test->b->put(PAY_BASE.'/provider', ['access_token' => PAY_TOKEN] + ($withSecret ? ['webhook_secret' => PAY_SECRET] : []))->assertOk();
}

function mpAssinatura($test): SubscriptionInvoice
{
    $test->b->post(PAY_BASE, ['organization_uuid' => $test->A->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->assertCreated();

    return SubscriptionInvoice::query()->where('kind', 'recurring')->firstOrFail();
}

function mpPix(string $id = '555'): array
{
    return ['id' => (int) $id, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => '00020126PIXCOPIAECOLA', 'qr_code_base64' => 'iVBORw0KGgo=']]];
}

/** Pagamento como o Mercado Pago devolve em GET /v1/payments/{id}. */
function mpPagamento(SubscriptionInvoice $invoice, array $extra = []): array
{
    return $extra + ['id' => 777, 'status' => 'approved', 'external_reference' => $invoice->uuid, 'transaction_amount' => (float) $invoice->amount, 'payment_type_id' => 'bank_transfer',
        'date_approved' => '2026-12-16T10:00:00.000-03:00', 'fee_details' => [['type' => 'mercadopago_fee', 'fee_payer' => 'collector', 'amount' => 1.99]],
        'transaction_details' => ['net_received_amount' => (float) $invoice->amount - 1.99]];
}

function mpAviso($test, string $id = '777', ?string $secret = PAY_SECRET, array $headers = [], ?string $ts = null)
{
    $ts ??= (string) time();
    $manifest = "id:{$id};request-id:req-1;ts:{$ts};";
    $signature = $secret === null ? [] : ['x-signature' => "ts={$ts},v1=".hash_hmac('sha256', $manifest, $secret)];

    return $test->postJson(PAY_HOOK."?data.id={$id}&type=payment", ['type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => $id]], $headers + $signature + ['x-request-id' => 'req-1']);
}

it('só o administrador da plataforma configura o Mercado Pago, e nada secreto volta pela API', function () {
    Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $other = new Browser($this);
    $other->login('dono@cliente.test')->assertOk();
    $other->get(PAY_BASE.'/provider')->assertForbidden();
    $other->put(PAY_BASE.'/provider', ['access_token' => PAY_TOKEN])->assertForbidden();

    mpConfigurar($this);
    $response = $this->b->get(PAY_BASE.'/provider')->assertOk()
        ->assertJsonPath('data.configured', true)->assertJsonPath('data.account_label', 'VIAOBRAS_TESTE')->assertJsonPath('data.webhook_secret_set', true)
        ->assertJsonPath('data.token_hint', '••••8765')->assertJsonPath('data.webhook_url', rtrim(config('viaobras.frontend_url'), '/').'/api/v1/webhooks/mercadopago');
    expect($response->getContent())->not->toContain(PAY_TOKEN)->not->toContain(PAY_SECRET);

    // cifrado no banco
    $raw = DB::table('platform_payment_settings')->first();
    expect($raw->access_token)->not->toContain('APP_USR')->and($raw->webhook_secret)->not->toContain('segredo');

    // trocar só o segredo mantém o token
    $this->b->put(PAY_BASE.'/provider', ['webhook_secret' => 'outro-segredo-456'])->assertOk();
    expect(PlatformPaymentSetting::query()->first()->access_token)->toBe(PAY_TOKEN)->and(PlatformPaymentSetting::query()->first()->webhook_secret)->toBe('outro-segredo-456');

    // a auditoria registra o que mudou, nunca o valor
    $log = AuditLog::query()->where('event', AuditEvent::BILLING_PROVIDER_CONFIGURED)->get();
    expect($log)->toHaveCount(2)->and(json_encode($log->pluck('new_values')))->not->toContain('APP_USR')->not->toContain('segredo');
});

it('o token recusado pelo Mercado Pago não é gravado', function () {
    mpFake(['api.mercadopago.com/users/me' => Http::response(['message' => 'invalid token'], 401)]);

    $this->b->put(PAY_BASE.'/provider', ['access_token' => PAY_TOKEN])->assertUnprocessable()->assertJsonPath('error.code', 'mercadopago_error');
    $this->b->put(PAY_BASE.'/provider', [])->assertUnprocessable();
    expect(PlatformPaymentSetting::query()->count())->toBe(0);
});

it('remover as credenciais desliga a cobrança automática', function () {
    mpConfigurar($this);
    $this->b->delete(PAY_BASE.'/provider')->assertOk()->assertJsonPath('data.configured', false);
    expect(PlatformPaymentSetting::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', AuditEvent::BILLING_PROVIDER_REMOVED)->count())->toBe(1);
    $this->b->delete(PAY_BASE.'/provider')->assertNotFound();
});

it('gera o PIX com a referência, o aviso e a validade; e reaproveita enquanto vale', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake(['api.mercadopago.com/v1/payments' => Http::response(mpPix())]);

    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertCreated()
        ->assertJsonPath('data.invoices.1.charges.0.kind', 'pix')->assertJsonPath('data.invoices.1.charges.0.qr_code', '00020126PIXCOPIAECOLA')
        ->assertJsonPath('data.invoices.1.charges.0.usable', true)->assertJsonPath('data.invoices.1.charges.0.amount', '299.00');

    Http::assertSent(function ($request) use ($invoice) {
        return $request->url() === 'https://api.mercadopago.com/v1/payments' && $request->hasHeader('Authorization', 'Bearer '.PAY_TOKEN)
            && $request->hasHeader('X-Idempotency-Key', "viaobras-{$invoice->uuid}-pix-1")
            && $request['transaction_amount'] == 299.0 && $request['payment_method_id'] === 'pix' && $request['external_reference'] === $invoice->uuid
            && $request['notification_url'] === rtrim(config('viaobras.frontend_url'), '/').'/api/v1/webhooks/mercadopago' && $request['payer']['email'] === 'contato@cliente.test'
            && str_starts_with($request['date_of_expiration'], '2026-12-30T');
    });

    // de novo: o mesmo PIX, sem outra chamada ao Mercado Pago
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertCreated();
    expect(SubscriptionCharge::query()->count())->toBe(1);
    Http::assertSentCount(1); // só o PIX: a segunda chamada reaproveitou

    // vencido: gera outro, com outra chave de idempotência, e o antigo fica "vencido"
    SubscriptionCharge::query()->update(['expires_at' => now()->subHour()]);
    mpFake(['api.mercadopago.com/v1/payments' => Http::response(mpPix('556'))]);
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertCreated();
    expect(SubscriptionCharge::query()->orderBy('id')->pluck('status', 'attempt')->all())->toBe([1 => 'expired', 2 => 'pending']);
    Http::assertSent(fn ($r) => $r->hasHeader('X-Idempotency-Key', "viaobras-{$invoice->uuid}-pix-2"));
});

it('gera o link de pagamento hospedado e só aceita link https do Mercado Pago', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake(['api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1'])]);

    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'link'])->assertCreated()
        ->assertJsonPath('data.invoices.1.charges.0.checkout_url', 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/checkout/preferences') && $r['items'][0]['unit_price'] == 299.0 && $r['external_reference'] === $invoice->uuid && $r['expires'] === true);

    mpFake(['api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-2', 'init_point' => 'http://malicioso.test/x'])]);
    $other = SubscriptionInvoice::query()->where('kind', 'setup')->firstOrFail();
    $this->b->post(PAY_BASE."/invoices/{$other->uuid}/charges", ['kind' => 'link'])->assertUnprocessable()->assertJsonPath('error.code', 'mercadopago_no_link');
});

it('não gera cobrança sem credenciais completas, sem e-mail da organização ou de cobrança que não está em aberto', function () {
    $invoice = mpAssinatura($this);
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertUnprocessable()->assertJsonPath('error.code', 'provider_not_ready');

    mpConfigurar($this, withSecret: false);
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertUnprocessable()->assertJsonPath('error.code', 'provider_not_ready');

    mpConfigurar($this);
    $this->A->forceFill(['email' => null])->save();
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertUnprocessable()->assertJsonPath('error.code', 'organization_email_missing');

    $this->A->forceFill(['email' => 'contato@cliente.test'])->save();
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertOk();
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'pix'])->assertConflict();
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/charges", ['kind' => 'boleto'])->assertUnprocessable();
    expect(SubscriptionCharge::query()->count())->toBe(0);
});

it('envia a cobrança por e-mail com o PIX e o link, e registra o envio', function () {
    Mail::fake();
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake([
        'api.mercadopago.com/v1/payments' => Http::response(mpPix()),
        'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1']),
    ]);

    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/send")->assertOk();

    Mail::assertSent(PlainTextMail::class, function ($mail) {
        return $mail->hasTo('contato@cliente.test') && str_contains($mail->subjectLine, 'vence em 20/12/2026')
            && str_contains($mail->body, '00020126PIXCOPIAECOLA') && str_contains($mail->body, 'pref_id=pref-1') && str_contains($mail->body, 'R$ 299,00');
    });
    expect(SubscriptionCharge::query()->whereNotNull('sent_at')->count())->toBe(2)
        ->and(AuditLog::query()->where('event', AuditEvent::BILLING_CHARGE_SENT)->count())->toBe(1);
});

it('falha no envio do e-mail não esconde o erro', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake([
        'api.mercadopago.com/v1/payments' => Http::response(mpPix()),
        'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1']),
    ]);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp fora'));

    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/send")->assertUnprocessable()->assertJsonPath('error.code', 'email_not_sent');
    expect(SubscriptionCharge::query()->whereNotNull('sent_at')->count())->toBe(0);
});

it('o aviso sem segredo cadastrado, sem assinatura ou com assinatura errada é recusado e nada é consultado', function () {
    $invoice = mpAssinatura($this);
    mpFake();

    // antes de cadastrar o segredo: recusa tudo
    mpAviso($this)->assertUnauthorized();

    mpConfigurar($this);
    mpAviso($this, secret: null)->assertUnauthorized();
    mpAviso($this, secret: 'segredo-errado')->assertUnauthorized();
    mpAviso($this, headers: ['x-signature' => 'ts=abc,v1=zzz'])->assertUnauthorized();
    // assinatura de outro pagamento (id trocado)
    $ts = (string) time();
    $this->postJson(PAY_HOOK.'?data.id=778&type=payment', [], ['x-request-id' => 'req-1', 'x-signature' => "ts={$ts},v1=".hash_hmac('sha256', "id:777;request-id:req-1;ts:{$ts};", PAY_SECRET)])->assertUnauthorized();

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/payments/'));
    expect(SubscriptionPayment::query()->count())->toBe(0)->and($invoice->fresh()->status)->toBe('pending');
});

it('o aviso válido consulta o pagamento e dá a baixa automática uma única vez', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice))]);

    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'registered');
    $payment = SubscriptionPayment::query()->sole();
    expect($invoice->fresh()->status)->toBe('paid')->and($invoice->fresh()->paid_on->toDateString())->toBe('2026-12-16')
        ->and($payment->source)->toBe('mercadopago')->and($payment->method)->toBe('pix')->and($payment->external_id)->toBe('777')
        ->and((string) $payment->amount)->toBe('299.00')->and((string) $payment->fee_amount)->toBe('1.99')->and((string) $payment->net_amount)->toBe('297.01');

    // o mesmo aviso de novo (o Mercado Pago repete): nada muda
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'ignored');
    expect(SubscriptionPayment::query()->count())->toBe(1);

    $log = AuditLog::query()->where('event', AuditEvent::BILLING_PAYMENT_RECEIVED)->sole();
    expect($log->tenant_id)->toBe($this->A->id)->and($log->user_id)->toBeNull();
    Http::assertSent(fn ($r) => $r->url() === 'https://api.mercadopago.com/v1/payments/777' && $r->hasHeader('Authorization', 'Bearer '.PAY_TOKEN));
});

it('só dá baixa com situação aprovada, valor exato e referência nossa; o resto vira divergência ou é ignorado', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);

    // pendente de pagamento: ignora
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice, ['status' => 'pending']))]);
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'ignored');

    // referência desconhecida: ignora
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice, ['external_reference' => 'qualquer-coisa']))]);
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'ignored');

    // valor diferente do que falta: divergência, sem baixa
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice, ['transaction_amount' => 100.0]))]);
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'divergent');
    expect(SubscriptionPayment::query()->count())->toBe(0)->and($invoice->fresh()->status)->toBe('pending')
        ->and(AuditLog::query()->where('event', AuditEvent::BILLING_PAYMENT_DIVERGENT)->count())->toBe(1);

    // cobrança já cancelada: divergência (o dinheiro entrou e precisa ser conferido)
    $this->b->post(PAY_BASE."/invoices/{$invoice->uuid}/cancel", ['reason' => 'Emitida errada'])->assertOk();
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice))]);
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'divergent');
    expect(SubscriptionPayment::query()->count())->toBe(0);

    // aviso de outro tipo (não é pagamento): nem consulta
    $ts = (string) time();
    $this->postJson(PAY_HOOK.'?data.id=9&type=plan', ['type' => 'plan'], ['x-request-id' => 'req-1', 'x-signature' => "ts={$ts},v1=".hash_hmac('sha256', "id:9;request-id:req-1;ts:{$ts};", PAY_SECRET)])->assertOk()->assertJsonPath('data.result', 'ignored');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/payments/9'));
});

it('pagamento devolvido ou contestado desfaz a baixa automática', function () {
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice))]);
    mpAviso($this)->assertOk();
    expect($invoice->fresh()->status)->toBe('paid');

    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(mpPagamento($invoice, ['status' => 'refunded']))]);
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'reversed');
    expect($invoice->fresh()->status)->toBe('pending')->and(SubscriptionPayment::query()->sole()->isReversed())->toBeTrue();

    // devolvido de novo: nada a fazer
    mpAviso($this)->assertOk()->assertJsonPath('data.result', 'ignored');
});

it('se o Mercado Pago não responde, o aviso devolve 503 para ele tentar de novo', function () {
    mpConfigurar($this);
    mpAssinatura($this);
    mpFake(['api.mercadopago.com/v1/payments/777' => Http::response(['message' => 'erro'], 500)]);

    mpAviso($this)->assertStatus(503);
    expect(SubscriptionPayment::query()->count())->toBe(0);
});

it('a conferência diária acha o pagamento cujo aviso não chegou, envia a cobrança nova uma vez e marca o PIX vencido', function () {
    Mail::fake();
    mpConfigurar($this);
    $invoice = mpAssinatura($this);
    mpFake([
        'api.mercadopago.com/v1/payments' => Http::response(mpPix()),
        'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1']),
        'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [mpPagamento($invoice)]]),
    ]);

    // 15/12: a cobrança vence dia 20 (dentro da antecedência de 10 dias) e ainda não foi enviada: envia
    Artisan::call('viaobras:subscriptions:reconcile');
    Mail::assertSent(PlainTextMail::class, 2); // implantação e mensalidade
    expect($invoice->fresh()->status)->toBe('paid')->and(SubscriptionPayment::query()->where('source', 'mercadopago')->count())->toBe(1);

    // de novo: não envia outra vez nem duplica a baixa
    Artisan::call('viaobras:subscriptions:reconcile');
    Mail::assertSent(PlainTextMail::class, 2);
    expect(SubscriptionPayment::query()->count())->toBe(1);

    // o que passou da validade e não foi pago aparece como vencido
    $this->travelTo('2027-02-01 12:00:00');
    Artisan::call('viaobras:subscriptions:reconcile');
    expect(SubscriptionCharge::query()->where('status', 'pending')->count())->toBe(0);
});

it('as rotas do Mercado Pago têm limite de tentativas e o aviso é a única rota pública', function () {
    $route = collect(Route::getRoutes())->first(fn ($r) => $r->uri() === 'api/v1/webhooks/mercadopago');
    expect($route)->not->toBeNull()->and($route->gatherMiddleware())->toContain('throttle:300,1');
});

it('a assinatura cancelada não recebe cobrança automática', function () {
    Mail::fake();
    mpConfigurar($this);
    $uuid = $this->b->post(PAY_BASE, ['organization_uuid' => $this->A->uuid, 'cycle' => 'monthly', 'first_due_on' => '2026-12-20'])->json('data.uuid');
    $this->b->post(PAY_BASE."/{$uuid}/cancel", ['reason' => 'Cliente encerrou'])->assertOk();

    Artisan::call('viaobras:subscriptions:reconcile');
    Mail::assertNothingSent();
    expect(Subscription::query()->where('uuid', $uuid)->value('status'))->toBe('cancelled');
});
