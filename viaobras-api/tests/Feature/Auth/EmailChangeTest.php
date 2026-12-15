<?php

use App\Models\AuditLog;
use App\Models\EmailChangeRequest;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Platform\Mail\PlainTextMail;
use App\Modules\Platform\Services\MailTemplates;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Troca do e-mail de acesso pelo próprio usuário: senha atual no pedido, confirmação por link enviado ao e-mail NOVO,
 * link de uso único e prazo, aviso ao endereço antigo, auditoria sem e-mail em claro.
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    Mail::fake();
    $this->A = Scenario::tenant();
    $this->user = Scenario::member($this->A, 'admin', ['email' => 'maria@antigo.test', 'name' => 'Maria DEMO']);
    $this->b = new Browser($this);
    $this->b->login($this->user->email)->assertOk();
});

function pedirTroca($test, string $email = 'maria@novo.test', string $senha = Scenario::PASSWORD)
{
    return $test->b->post('/api/v1/auth/email-change', ['email' => $email, 'current_password' => $senha]);
}

/** O link que foi para o e-mail novo (o token em claro só existe na mensagem). */
function tokenEnviado(string $para): string
{
    $mail = Mail::sent(PlainTextMail::class, fn (PlainTextMail $m) => $m->hasTo($para))->last();
    preg_match('#confirm-email\?token=([A-Za-z0-9]{64})#', $mail->body, $m);

    return $m[1];
}

it('pede a troca com a senha atual: manda o link só para o e-mail novo e não muda nada ainda', function () {
    pedirTroca($this)->assertStatus(202);

    Mail::assertSent(PlainTextMail::class, 1);
    Mail::assertSent(PlainTextMail::class, fn (PlainTextMail $m) => $m->hasTo('maria@novo.test') && str_contains($m->body, 'Maria DEMO') && str_contains($m->body, 'maria@novo.test'));
    $token = tokenEnviado('maria@novo.test');
    expect($this->user->refresh()->email)->toBe('maria@antigo.test')
        ->and(EmailChangeRequest::query()->sole()->token_hash)->toBe(hash('sha256', $token))->and(EmailChangeRequest::query()->sole()->token_hash)->not->toBe($token);
});

it('recusa senha errada, mesmo e-mail, e-mail de outra conta, formato inválido e quem não entrou', function () {
    pedirTroca($this, senha: 'senha-errada-123')->assertUnprocessable()->assertJsonPath('error.code', 'invalid_password');
    pedirTroca($this, 'MARIA@antigo.test')->assertUnprocessable()->assertJsonPath('error.code', 'email_unchanged');
    Scenario::member($this->A, 'member', ['email' => 'joao@exemplo.test']);
    pedirTroca($this, 'JOAO@exemplo.test')->assertUnprocessable()->assertJsonPath('error.code', 'email_taken');
    pedirTroca($this, 'isso-nao-e-email')->assertUnprocessable();
    $this->postJson('/api/v1/auth/email-change', ['email' => 'x@y.test', 'current_password' => Scenario::PASSWORD])->assertUnauthorized();

    Mail::assertNothingSent();
    expect(EmailChangeRequest::query()->count())->toBe(0);
});

it('confirma pelo link: troca o e-mail, o login passa a ser o novo, revoga tokens de API e avisa o endereço antigo', function () {
    $this->user->createToken('integracao');
    pedirTroca($this, 'Maria@Novo.test')->assertStatus(202);
    $token = tokenEnviado('maria@novo.test');

    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertOk()->assertJsonPath('email', 'maria@novo.test');

    expect($this->user->refresh()->email)->toBe('maria@novo.test')->and($this->user->tokens()->count())->toBe(0)->and(EmailChangeRequest::query()->count())->toBe(0);
    Mail::assertSent(PlainTextMail::class, fn (PlainTextMail $m) => $m->hasTo('maria@antigo.test') && str_contains($m->body, 'maria@novo.test'));

    $novo = new Browser($this);
    $novo->login('maria@novo.test')->assertOk();
    (new Browser($this))->login('maria@antigo.test')->assertUnauthorized();
});

it('o link vale uma vez só', function () {
    pedirTroca($this)->assertStatus(202);
    $token = tokenEnviado('maria@novo.test');

    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertOk();
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_email_change_token');
});

it('link vencido, inventado ou fora do formato não troca nada', function () {
    pedirTroca($this)->assertStatus(202);
    $token = tokenEnviado('maria@novo.test');

    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_email_change_token');
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => 'curto'])->assertUnprocessable();
    $this->postJson('/api/v1/auth/email-change/confirm', [])->assertUnprocessable();

    $this->travel(25)->hours();
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_email_change_token');
    expect($this->user->refresh()->email)->toBe('maria@antigo.test');
});

it('só o último pedido vale', function () {
    pedirTroca($this, 'primeiro@novo.test')->assertStatus(202);
    $primeiro = tokenEnviado('primeiro@novo.test');
    pedirTroca($this, 'segundo@novo.test')->assertStatus(202);
    $segundo = tokenEnviado('segundo@novo.test');

    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $primeiro])->assertUnprocessable();
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $segundo])->assertOk();
    expect($this->user->refresh()->email)->toBe('segundo@novo.test');
});

it('se o e-mail foi tomado por outra conta antes da confirmação, não troca', function () {
    pedirTroca($this)->assertStatus(202);
    $token = tokenEnviado('maria@novo.test');
    User::factory()->create(['email' => 'maria@novo.test']);

    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertUnprocessable()->assertJsonPath('error.code', 'email_taken');
    expect($this->user->refresh()->email)->toBe('maria@antigo.test');
});

it('o administrador da plataforma não troca o e-mail por aqui: a lista dele está na configuração do servidor', function () {
    config(['viaobras.platform_admins' => ['maria@antigo.test']]);

    pedirTroca($this)->assertForbidden()->assertJsonPath('error.code', 'platform_admin_email_locked');
    Mail::assertNothingSent();

    // mesmo com um link antigo em mãos, a confirmação também recusa
    config(['viaobras.platform_admins' => []]);
    pedirTroca($this)->assertStatus(202);
    $token = tokenEnviado('maria@novo.test');
    config(['viaobras.platform_admins' => ['maria@antigo.test']]);
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => $token])->assertForbidden();
    expect($this->user->refresh()->email)->toBe('maria@antigo.test');
});

it('se o e-mail não puder ser enviado, avisa e não deixa pedido pendente', function () {
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp fora do ar'));

    pedirTroca($this)->assertUnprocessable()->assertJsonPath('error.code', 'email_not_sent');
    expect(EmailChangeRequest::query()->count())->toBe(0)->and($this->user->refresh()->email)->toBe('maria@antigo.test');
});

it('audita o pedido e a troca sem guardar o e-mail em claro', function () {
    pedirTroca($this)->assertStatus(202);
    $this->postJson('/api/v1/auth/email-change/confirm', ['token' => tokenEnviado('maria@novo.test')])->assertOk();

    $events = AuditLog::query()->whereIn('event', AuditEvent::account())->get();
    expect($events->pluck('event')->sort()->values()->all())->toBe([AuditEvent::ACCOUNT_EMAIL_CHANGE_REQUESTED, AuditEvent::ACCOUNT_EMAIL_CHANGED])
        ->and($events->pluck('user_id')->unique()->all())->toBe([$this->user->id])
        ->and(json_encode($events->toArray()))->not->toContain('maria@novo.test')->not->toContain('maria@antigo.test');
});

it('a mensagem é uma das mensagens da plataforma e pode ser editada em Plataforma → E-mail', function () {
    expect(MailTemplates::KEYS)->toContain('email_change');
    $texto = app(MailTemplates::class)->describe('email_change');

    expect($texto['body'])->toContain('{{link}}')->and(collect($texto['variables'])->pluck('name')->all())->toBe(['nome', 'email_novo', 'link', 'validade']);
});
