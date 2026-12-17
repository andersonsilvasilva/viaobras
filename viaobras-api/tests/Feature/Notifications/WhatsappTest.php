<?php

use App\Models\AuditLog;
use App\Models\Notification;
use App\Modules\Audit\AuditEvent;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Notifications\Support\PhoneNumber;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/* Avisos por WhatsApp: celular e escolhas de cada pessoa, envio junto do aviso do sino e tela da plataforma. Dados "DEMO". */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    $this->owner = Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test'], 'viaobras.frontend_url' => 'https://app.exemplo.test']);
    $this->b = new Browser($this);
    $this->b->login($this->owner->email)->assertOk();
});

function ligarWhatsapp(): void
{
    config(['viaobras.whatsapp' => ['url' => 'http://evolution.test', 'instance' => 'viaobras', 'token' => 'segredo-da-instancia']]);
}

function avisarFinanceiro(object $t): ?Notification
{
    $t->owner->refresh();

    return app(TenantContext::class)->run($t->A, function () use ($t) {
        $n = app(Notifier::class)->send($t->owner, 'finance.due', 'Contas para acompanhar hoje', '2 contas a pagar vencidas.', '/financeiro/lancamentos');
        app()->terminate(); // roda o que ficou para depois da resposta

        return $n;
    });
}

it('normaliza o celular: DDD ganha 55, exterior passa e lixo é recusado', function () {
    expect(PhoneNumber::normalize('(47) 99999-8888'))->toBe('5547999998888')
        ->and(PhoneNumber::normalize('+55 47 3333-4444'))->toBe('554733334444')
        ->and(PhoneNumber::normalize('+351 912 345 678'))->toBe('351912345678')
        ->and(PhoneNumber::normalize('1234'))->toBeNull()
        ->and(PhoneNumber::normalize(null))->toBeNull()
        ->and(PhoneNumber::pretty('5547999998888'))->toBe('+55 (47) 99999-8888');
});

it('cada pessoa salva o próprio celular e as situações que quer receber', function () {
    $this->b->get('/api/v1/notifications/preferences')->assertOk()->assertJsonPath('data.whatsapp_phone', '')
        ->assertJsonPath('data.whatsapp_types', [])->assertJsonPath('data.whatsapp_available', false)
        ->assertJsonCount(3, 'data.options');

    $this->b->put('/api/v1/notifications/preferences', ['whatsapp_phone' => '(47) 99999-8888', 'whatsapp_types' => ['finance', 'finance', 'measurements']])
        ->assertOk()->assertJsonPath('data.whatsapp_phone', '+55 (47) 99999-8888')->assertJsonPath('data.whatsapp_types', ['finance', 'measurements']);
    expect($this->owner->fresh()->whatsapp_phone)->toBe('5547999998888')
        ->and($this->root->fresh()->whatsapp_phone)->toBeNull(); // a outra pessoa não muda

    $this->b->put('/api/v1/notifications/preferences', ['whatsapp_phone' => '', 'whatsapp_types' => ['finance']])
        ->assertOk()->assertJsonPath('data.whatsapp_types', []); // sem celular, nada é escolhido
});

it('recusa celular inválido e situação desconhecida', function () {
    $this->b->put('/api/v1/notifications/preferences', ['whatsapp_phone' => '123', 'whatsapp_types' => []])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_phone');
    $this->b->put('/api/v1/notifications/preferences', ['whatsapp_phone' => '(47) 99999-8888', 'whatsapp_types' => ['segredos']])->assertUnprocessable();
    expect($this->owner->fresh()->whatsapp_phone)->toBeNull();
});

it('manda o aviso por WhatsApp só para quem informou o celular e marcou a situação', function () {
    ligarWhatsapp();
    Http::fake(['evolution.test/*' => Http::response(['key' => 'ok'])]);
    $this->owner->forceFill(['whatsapp_phone' => '5547999998888', 'whatsapp_types' => ['finance']])->save();

    expect(avisarFinanceiro($this))->not->toBeNull();

    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://evolution.test/message/sendText/viaobras'
        && $r->hasHeader('apikey', 'segredo-da-instancia') && $r['number'] === '5547999998888'
        && str_contains($r['text'], 'Contas para acompanhar hoje') && str_contains($r['text'], 'https://app.exemplo.test/financeiro/lancamentos'));
});

it('não manda por WhatsApp sem celular, sem a situação marcada ou com o WhatsApp desligado', function () {
    Http::fake();
    ligarWhatsapp();

    avisarFinanceiro($this); // sem celular
    $this->owner->forceFill(['whatsapp_phone' => '5547999998888', 'whatsapp_types' => ['measurements']])->save();
    avisarFinanceiro($this); // celular, mas outra situação
    $this->owner->forceFill(['whatsapp_types' => ['finance']])->save();
    config(['viaobras.whatsapp' => ['url' => null, 'instance' => null, 'token' => null]]);
    avisarFinanceiro($this); // WhatsApp não configurado

    Http::assertNothingSent();
    expect(Notification::query()->withoutGlobalScopes()->where('user_id', $this->owner->id)->count())->toBe(3); // o sino sempre funciona
});

it('o WhatsApp fora do ar não impede o aviso do sino', function () {
    ligarWhatsapp();
    Http::fake(['evolution.test/*' => Http::response(['error' => 'x'], 500)]);
    $this->owner->forceFill(['whatsapp_phone' => '5547999998888', 'whatsapp_types' => ['finance']])->save();

    expect(avisarFinanceiro($this))->not->toBeNull();
    $this->b->get('/api/v1/notifications')->assertJsonPath('unread_count', 1);
});

it('a mensagem de teste exige celular salvo e o WhatsApp conectado', function () {
    ligarWhatsapp();
    $this->b->post('/api/v1/notifications/preferences/test')->assertUnprocessable()->assertJsonPath('error.code', 'no_phone');

    $this->owner->forceFill(['whatsapp_phone' => '5547999998888'])->save();
    Http::fake([
        'evolution.test/instance/connectionState/*' => Http::sequence()->push(['instance' => ['state' => 'close']])->push(['instance' => ['state' => 'open']]),
        'evolution.test/message/sendText/*' => Http::response(['key' => 'ok']),
    ]);
    $this->b->post('/api/v1/notifications/preferences/test')->assertUnprocessable()->assertJsonPath('error.code', 'whatsapp_off');
    $this->b->post('/api/v1/notifications/preferences/test')->assertOk();
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message/sendText/') && $r['number'] === '5547999998888');
});

it('só o administrador da plataforma vê e desconecta o WhatsApp do ViaObras', function () {
    $this->b->get('/api/v1/platform/whatsapp')->assertForbidden();
    $this->b->post('/api/v1/platform/whatsapp/disconnect', ['current_password' => Scenario::PASSWORD])->assertForbidden();
});

it('a plataforma vê "não ligado", o celular conectado, o QR Code e desconecta com a senha, auditando', function () {
    $root = new Browser($this);
    $root->login($this->root->email)->assertOk();

    $root->get('/api/v1/platform/whatsapp')->assertOk()->assertJsonPath('data.configured', false)->assertJsonPath('data.state', 'unavailable');

    ligarWhatsapp();
    Http::fake([
        'evolution.test/instance/connectionState/*' => Http::sequence()
            ->push(['instance' => ['state' => 'close']])->push(['instance' => ['state' => 'open']])->push(['instance' => ['state' => 'open']]),
        'evolution.test/instance/connect/*' => Http::response(['base64' => 'data:image/png;base64,AAA', 'pairingCode' => 'ABCD-1234']),
        'evolution.test/instance/fetchInstances*' => Http::response([['ownerJid' => '5547999998888@s.whatsapp.net']]),
        'evolution.test/message/sendText/*' => Http::response(['key' => 'ok']),
        'evolution.test/instance/logout/*' => Http::response(['status' => 'SUCCESS']),
    ]);

    $root->get('/api/v1/platform/whatsapp?qr=1')->assertOk()->assertJsonPath('data.state', 'close')->assertJsonPath('data.qr', 'data:image/png;base64,AAA');
    $root->get('/api/v1/platform/whatsapp')->assertOk()->assertJsonPath('data.state', 'open')->assertJsonPath('data.owner', '+55 (47) 99999-8888')->assertJsonPath('data.qr', null);

    $root->post('/api/v1/platform/whatsapp/test')->assertOk()->assertJsonPath('data.sent_to', '+55 (47) 99999-8888'); // sem celular salvo, vai para o conectado
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message/sendText/') && $r['number'] === '5547999998888');

    $root->post('/api/v1/platform/whatsapp/disconnect', ['current_password' => 'errada'])->assertUnprocessable();
    $root->post('/api/v1/platform/whatsapp/disconnect', ['current_password' => Scenario::PASSWORD])->assertOk();
    expect(AuditLog::query()->where('event', AuditEvent::WHATSAPP_DISCONNECTED)->count())->toBe(1);
});
