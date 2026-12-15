<?php

use App\Enums\MembershipStatus;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\UserInvitation;
use App\Modules\Access\Mail\InvitationMail;
use App\Modules\Audit\AuditEvent;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Fx;
use Tests\Support\Scenario;

/*
 * Entrada de cliente novo (ONBOARDING_MODELO.md): só o administrador da plataforma cria a organização, convida o
 * primeiro administrador e define o plano; os limites bloqueiam apenas o que é novo.
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);
    Mail::fake();

    $this->b = new Browser($this);
    $this->b->login($this->root->email)->assertOk();
});

function novaOrganizacao(array $extra = []): array
{
    return ['name' => 'DEMO Construtora Nova', 'admin_email' => 'dono@nova.test', 'plan' => 'start', ...$extra];
}

function aceiteDoConvite(string $token): array
{
    return ['token' => $token, 'name' => 'DEMO Convidado', 'password' => Scenario::PASSWORD, 'password_confirmation' => Scenario::PASSWORD];
}

/** Cria pela plataforma e aceita o convite; devolve a organização e o navegador do novo administrador. */
function organizacaoAceita($test, array $extra = []): array
{
    $test->b->post('/api/v1/platform/organizations', novaOrganizacao($extra))->assertCreated();
    $test->postJson('/api/v1/invitations/accept', aceiteDoConvite(Mail::sent(InvitationMail::class)->last()->token))->assertCreated();

    $owner = new Browser($test);
    $owner->login('dono@nova.test')->assertOk();

    return [Tenant::query()->where('name', 'DEMO Construtora Nova')->firstOrFail(), $owner];
}

it('só o administrador da plataforma: o admin de uma organização recebe 403', function () {
    Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $other = new Browser($this);
    $other->login('dono@cliente.test')->assertOk();

    $other->get('/api/v1/platform/organizations')->assertForbidden();
    $other->post('/api/v1/platform/organizations', novaOrganizacao())->assertForbidden();
    $other->put("/api/v1/platform/organizations/{$this->A->uuid}/plan", ['plan' => null])->assertForbidden();
    $other->post("/api/v1/platform/organizations/{$this->A->uuid}/admin-invitation", ['email' => 'x@y.test'])->assertForbidden();
    expect(Tenant::query()->count())->toBe(1);
});

it('cria a organização com o plano, envia o convite e o convidado entra como administrador', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao())
        ->assertCreated()->assertJsonPath('email_sent', true)
        ->assertJsonPath('data.max_users', 2)->assertJsonPath('data.max_active_projects', 2)
        ->assertJsonPath('data.awaiting_admin', true)->assertJsonPath('data.admin_invitation.email', 'dono@nova.test');

    Mail::assertSent(InvitationMail::class, fn (InvitationMail $m) => $m->hasTo('dono@nova.test') && $m->tenantName === 'DEMO Construtora Nova');
    $tenant = Tenant::query()->where('name', 'DEMO Construtora Nova')->firstOrFail();
    expect(Role::query()->forTenant($tenant->id)->where('is_system', true)->pluck('name')->sort()->values()->all())->toBe(['admin', 'member', 'viewer'])
        ->and(TenantUser::query()->where('tenant_id', $tenant->id)->count())->toBe(0);

    $this->postJson('/api/v1/invitations/accept', aceiteDoConvite(Mail::sent(InvitationMail::class)->last()->token))->assertCreated();

    $owner = new Browser($this);
    $owner->login('dono@nova.test')->assertOk()->assertJsonPath('is_platform_admin', false);
    $owner->get('/api/v1/members')->assertOk();
});

it('recusa nome repetido e plano desconhecido, sem criar nada', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao())->assertCreated();

    $this->b->post('/api/v1/platform/organizations', novaOrganizacao(['name' => 'demo construtora NOVA']))->assertConflict();
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao(['name' => 'DEMO Outra', 'plan' => 'gratis']))->assertUnprocessable();
    expect(Tenant::query()->count())->toBe(2);
});

it('reenvia o convite para outro e-mail, invalidando o anterior', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao(['admin_email' => 'errado@nova.test']))->assertCreated();
    $old = Mail::sent(InvitationMail::class)->last()->token;
    $uuid = Tenant::query()->where('name', 'DEMO Construtora Nova')->value('uuid');

    $this->b->post("/api/v1/platform/organizations/{$uuid}/admin-invitation", ['email' => 'dono@nova.test'])
        ->assertCreated()->assertJsonPath('data.admin_invitation.email', 'dono@nova.test');

    $this->postJson('/api/v1/invitations/accept', aceiteDoConvite($old))->assertStatus(410);
    expect(UserInvitation::query()->withoutGlobalScopes()->pending()->count())->toBe(1);
});

it('não convida para organização que já tem usuários: a plataforma não entra no que é do cliente', function () {
    $this->b->post("/api/v1/platform/organizations/{$this->A->uuid}/admin-invitation", ['email' => 'intruso@exemplo.test'])
        ->assertConflict()->assertJsonPath('error.code', 'organization_has_members');
    Mail::assertNothingSent();
});

it('limita usuários: convite em aberto ocupa vaga, vencido não, e ampliar o plano libera', function () {
    [$tenant, $owner] = organizacaoAceita($this);
    $role = Role::query()->forTenant($tenant->id)->where('name', 'member')->value('id');

    $owner->post('/api/v1/invitations', ['email' => 'dois@nova.test', 'role_id' => $role])->assertCreated();
    $owner->post('/api/v1/invitations', ['email' => 'tres@nova.test', 'role_id' => $role])
        ->assertUnprocessable()->assertJsonPath('error.code', 'plan_limit_users');

    UserInvitation::query()->withoutGlobalScopes()->where('email', 'dois@nova.test')->update(['expires_at' => now()->subDay()]);
    $owner->post('/api/v1/invitations', ['email' => 'tres@nova.test', 'role_id' => $role])->assertCreated();

    $this->b->put("/api/v1/platform/organizations/{$tenant->uuid}/plan", ['plan' => 'pro'])->assertOk()->assertJsonPath('data.max_users', 5);
    $owner->post('/api/v1/invitations', ['email' => 'quatro@nova.test', 'role_id' => $role])->assertCreated();
});

it('não reativa nem aceita convite acima do limite', function () {
    [$tenant, $owner] = organizacaoAceita($this, ['plan' => 'enterprise', 'max_users' => 2]);
    $role = Role::query()->forTenant($tenant->id)->where('name', 'member')->value('id');
    $suspended = Scenario::member($tenant, 'member', status: MembershipStatus::Suspended);
    $owner->post('/api/v1/invitations', ['email' => 'dois@nova.test', 'role_id' => $role])->assertCreated();
    $token = Mail::sent(InvitationMail::class)->last()->token;
    Scenario::member($tenant, 'member'); // a vaga é ocupada antes do aceite
    $membership = TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $suspended->id)->value('id');

    $owner->post("/api/v1/members/{$membership}/reactivate")->assertUnprocessable()->assertJsonPath('error.code', 'plan_limit_users');
    $this->postJson('/api/v1/invitations/accept', aceiteDoConvite($token))
        ->assertUnprocessable()->assertJsonPath('error.code', 'plan_limit_users');
});

it('limita obras ativas na criação e na reabertura; concluir libera a vaga', function () {
    [$tenant, $owner] = organizacaoAceita($this, ['plan' => 'enterprise', 'max_active_projects' => 1]);
    $company = DB::table('companies')->where('id', Fx::company($tenant->id))->value('uuid');
    $payload = ['company_uuid' => $company, 'name' => 'DEMO Obra 1'];

    $first = $owner->post('/api/v1/projects', $payload)->assertCreated()->json('data.uuid');
    $owner->post('/api/v1/projects', ['name' => 'DEMO Obra 2'] + $payload)
        ->assertUnprocessable()->assertJsonPath('error.code', 'plan_limit_projects');

    $owner->post("/api/v1/projects/{$first}/status", ['status' => 'in_progress'])->assertOk();
    $owner->post("/api/v1/projects/{$first}/status", ['status' => 'completed'])->assertOk();
    $owner->post('/api/v1/projects', ['name' => 'DEMO Obra 2'] + $payload)->assertCreated();

    $owner->post("/api/v1/projects/{$first}/status", ['status' => 'in_progress', 'reason' => 'DEMO reabertura'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'plan_limit_projects');
    expect(app(TenantContext::class)->run($tenant, fn () => Project::query()->where('uuid', $first)->value('status')))->toBe('completed');
});

it('organização sem plano não tem limite', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao(['plan' => null]))
        ->assertCreated()->assertJsonPath('data.max_users', null)->assertJsonPath('data.max_active_projects', null);
});

it('só o administrador da plataforma edita ou exclui organização', function () {
    Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $other = new Browser($this);
    $other->login('dono@cliente.test')->assertOk();

    $other->put("/api/v1/platform/organizations/{$this->A->uuid}", ['name' => 'DEMO Invadida'])->assertForbidden();
    $other->delete("/api/v1/platform/organizations/{$this->A->uuid}", ['confirm_name' => $this->A->name])->assertForbidden();
    expect($this->A->refresh()->name)->not->toBe('DEMO Invadida')->and(Tenant::query()->count())->toBe(1);
});

it('edita o nome: recusa nome repetido ou curto, aceita o próprio nome e audita a troca', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao())->assertCreated();
    $uuid = Tenant::query()->where('name', 'DEMO Construtora Nova')->value('uuid');
    $url = "/api/v1/platform/organizations/{$uuid}";

    $this->b->put($url, ['name' => 'ab'])->assertUnprocessable();
    $this->b->put($url, ['name' => mb_strtolower($this->A->name)])->assertConflict()->assertJsonPath('error.code', 'organization_exists');
    $this->b->put($url, ['name' => 'DEMO Construtora Nova'])->assertOk();
    $this->b->put($url, ['name' => '  DEMO Construtora Renomeada  '])->assertOk()->assertJsonPath('data.name', 'DEMO Construtora Renomeada');

    $audit = AuditLog::query()->where('event', AuditEvent::TENANT_UPDATED)->where('entity_id', Tenant::query()->where('uuid', $uuid)->value('id'))->sole();
    expect($audit->old_values)->toBe(['name' => 'DEMO Construtora Nova', 'email' => null])->and($audit->new_values)->toBe(['name' => 'DEMO Construtora Renomeada', 'email' => null])
        ->and(Tenant::query()->where('uuid', $uuid)->value('slug'))->toBe('demo-construtora-nova');
});

it('exclui a organização que nunca foi usada: pede o nome, revoga o convite, some da lista e fica auditada', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao())->assertCreated()->assertJsonPath('data.delete_block', null);
    $tenant = Tenant::query()->where('name', 'DEMO Construtora Nova')->firstOrFail();
    $url = "/api/v1/platform/organizations/{$tenant->uuid}";
    $token = Mail::sent(InvitationMail::class)->last()->token;

    $this->b->delete($url, ['confirm_name' => 'outro nome'])->assertUnprocessable()->assertJsonPath('error.code', 'confirmation_mismatch');
    $this->b->delete($url, [])->assertUnprocessable();
    expect(Tenant::query()->count())->toBe(2);

    $this->b->delete($url, ['confirm_name' => 'demo construtora nova'])->assertOk();

    expect(Tenant::query()->count())->toBe(1)->and(Tenant::query()->withTrashed()->count())->toBe(2)
        ->and(UserInvitation::query()->withoutGlobalScopes()->pending()->count())->toBe(0);
    $this->postJson('/api/v1/invitations/accept', aceiteDoConvite($token))->assertStatus(410);
    $this->b->get('/api/v1/platform/organizations')->assertOk()->assertJsonCount(1, 'data');
    expect(AuditLog::query()->where('event', AuditEvent::TENANT_DELETED)->where('entity_id', $tenant->id)->sole()->user_id)->toBe($this->root->id);
    $this->b->delete($url, ['confirm_name' => 'DEMO Construtora Nova'])->assertNotFound();
});

it('não exclui organização em uso: com usuários (e portanto obras) ou com assinatura, nem a que só tem assinatura já excluída', function () {
    $this->b->get('/api/v1/platform/organizations')->assertOk()->assertJsonPath('data.0.delete_block', fn ($m) => str_contains($m, 'usuários'));
    $this->b->delete("/api/v1/platform/organizations/{$this->A->uuid}", ['confirm_name' => $this->A->name])
        ->assertConflict()->assertJsonPath('error.code', 'organization_in_use');

    $semUso = Tenant::factory()->create(['name' => 'DEMO Com Assinatura']);
    $semUso->forceFill(['plan' => 'pro'])->save();
    $this->b->post('/api/v1/platform/subscriptions', ['organization_uuid' => $semUso->uuid, 'cycle' => 'monthly', 'first_due_on' => now()->addDays(5)->toDateString()])->assertCreated();
    $this->b->delete("/api/v1/platform/organizations/{$semUso->uuid}", ['confirm_name' => 'DEMO Com Assinatura'])
        ->assertConflict()->assertJsonPath('error.code', 'organization_in_use');

    // a assinatura excluída (lógica) continua protegendo o histórico de cobranças
    $uuid = Subscription::query()->value('uuid');
    $this->b->post("/api/v1/platform/subscriptions/{$uuid}/cancel", ['reason' => 'Cliente encerrou o contrato'])->assertOk();
    $this->b->delete("/api/v1/platform/subscriptions/{$uuid}", ['reason' => 'Cadastro de teste'])->assertOk();
    $this->b->delete("/api/v1/platform/organizations/{$semUso->uuid}", ['confirm_name' => 'DEMO Com Assinatura'])
        ->assertConflict()->assertJsonPath('error.code', 'organization_in_use');

    expect(Tenant::query()->count())->toBe(2);
});

it('suspende a organização com motivo e ela perde o acesso na hora; reativar devolve; tudo auditado', function () {
    [$tenant, $owner] = organizacaoAceita($this);
    $url = "/api/v1/platform/organizations/{$tenant->uuid}";
    $owner->get('/api/v1/members')->assertOk();

    $this->b->post("{$url}/suspend", ['reason' => 'abc'])->assertUnprocessable();
    $this->b->post("{$url}/suspend", [])->assertUnprocessable();
    $this->b->post("{$url}/suspend", ['reason' => 'Falta de pagamento'])->assertOk()->assertJsonPath('data.status', 'suspended');

    $owner->get('/api/v1/members')->assertForbidden();
    $this->b->post("{$url}/suspend", ['reason' => 'Falta de pagamento'])->assertConflict()->assertJsonPath('error.code', 'tenant_already_suspended');

    $this->b->post("{$url}/reactivate")->assertOk()->assertJsonPath('data.status', 'active');
    $owner->get('/api/v1/members')->assertOk();
    $this->b->post("{$url}/reactivate")->assertConflict()->assertJsonPath('error.code', 'tenant_not_suspended');

    $events = AuditLog::query()->where('tenant_id', $tenant->id)->whereIn('event', [AuditEvent::TENANT_SUSPENDED, AuditEvent::TENANT_REACTIVATED])->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe([AuditEvent::TENANT_SUSPENDED, AuditEvent::TENANT_REACTIVATED])
        ->and($events[0]->metadata['reason'])->toBe('Falta de pagamento')->and($events->pluck('user_id')->unique()->all())->toBe([$this->root->id]);
});

it('a plataforma não suspende a organização da qual o próprio administrador é membro, e só o administrador suspende', function () {
    $this->b->post("/api/v1/platform/organizations/{$this->A->uuid}/suspend", ['reason' => 'Teste de bloqueio'])
        ->assertConflict()->assertJsonPath('error.code', 'cannot_suspend_own_organization');
    expect($this->A->refresh()->status->value)->toBe('active');

    Scenario::member($this->A, 'admin', ['email' => 'dono@cliente.test']);
    $other = new Browser($this);
    $other->login('dono@cliente.test')->assertOk();
    $other->post("/api/v1/platform/organizations/{$this->A->uuid}/suspend", ['reason' => 'Teste de bloqueio'])->assertForbidden();
    $other->post("/api/v1/platform/organizations/{$this->A->uuid}/reactivate")->assertForbidden();
});

it('edita o e-mail de contato: guarda em minúsculas, valida o formato, limpa quando vazio e audita', function () {
    $this->b->post('/api/v1/platform/organizations', novaOrganizacao())->assertCreated()->assertJsonPath('data.email', null);
    $tenant = Tenant::query()->where('name', 'DEMO Construtora Nova')->firstOrFail();
    $url = "/api/v1/platform/organizations/{$tenant->uuid}";

    $this->b->put($url, ['name' => 'DEMO Construtora Nova', 'email' => 'nao-e-email'])->assertUnprocessable();
    $this->b->put($url, ['name' => 'DEMO Construtora Nova', 'email' => 'Contato@Nova.TEST'])->assertOk()->assertJsonPath('data.email', 'contato@nova.test');
    expect($tenant->refresh()->email)->toBe('contato@nova.test');

    $this->b->put($url, ['name' => 'DEMO Construtora Nova', 'email' => 'contato@nova.test'])->assertOk();
    expect(AuditLog::query()->where('event', AuditEvent::TENANT_UPDATED)->where('entity_id', $tenant->id)->count())->toBe(1);

    $this->b->put($url, ['name' => 'DEMO Construtora Nova', 'email' => ''])->assertOk()->assertJsonPath('data.email', null);
    $this->b->put($url, ['name' => 'DEMO Construtora Nova'])->assertOk();
    $last = AuditLog::query()->where('event', AuditEvent::TENANT_UPDATED)->where('entity_id', $tenant->id)->orderByDesc('id')->first();
    expect($last->old_values['email'])->toBe('contato@nova.test')->and($last->new_values['email'])->toBeNull();
});
