<?php

use App\Enums\MembershipStatus;
use App\Models\Project;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\UserInvitation;
use App\Modules\Access\Mail\InvitationMail;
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
    expect(Role::query()->forTenant($tenant->id)->pluck('name')->sort()->values()->all())->toBe(['admin', 'member', 'viewer'])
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
