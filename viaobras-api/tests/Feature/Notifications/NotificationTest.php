<?php

use App\Models\Notification;
use App\Models\User;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/* Avisos (sino): cada pessoa vê só os próprios; resumo diário do Financeiro. Dados "DEMO". */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->B = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->other = Scenario::member($this->A, 'admin');
    $this->adminB = Scenario::member($this->B, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
});

/** Cria um aviso para a pessoa, dentro da organização. */
function avisar(object $t, User $user, string $title, ?string $key = null, $tenant = null): ?Notification
{
    return app(TenantContext::class)->run($tenant ?? $t->A, fn () => app(Notifier::class)->send($user, 'teste', $title, 'corpo', '/membros', $key));
}

it('lista só os avisos da própria pessoa, do mais novo ao mais antigo, e conta os não lidos', function () {
    avisar($this, $this->admin, 'DEMO primeiro');
    $this->travel(1)->minutes();
    avisar($this, $this->admin, 'DEMO segundo');
    avisar($this, $this->other, 'DEMO de outra pessoa');

    $r = $this->b->get('/api/v1/notifications')->assertOk()->assertJsonPath('unread_count', 2)->assertJsonCount(2, 'data');
    expect(array_column($r->json('data'), 'title'))->toBe(['DEMO segundo', 'DEMO primeiro'])
        ->and($r->json('data.0.read'))->toBeFalse();
});

it('marca um aviso e todos como lidos; aviso de outra pessoa ou de outra organização dá 404', function () {
    $mine = avisar($this, $this->admin, 'DEMO meu');
    avisar($this, $this->admin, 'DEMO meu 2');
    $theirs = avisar($this, $this->other, 'DEMO alheio');
    $foreign = avisar($this, $this->adminB, 'DEMO outra org', null, $this->B);

    $this->b->post("/api/v1/notifications/{$theirs->uuid}/read")->assertNotFound();
    $this->b->post("/api/v1/notifications/{$foreign->uuid}/read")->assertNotFound();
    $this->b->post("/api/v1/notifications/{$mine->uuid}/read")->assertOk();
    $this->b->get('/api/v1/notifications')->assertJsonPath('unread_count', 1);

    $this->b->post('/api/v1/notifications/read-all')->assertOk();
    $this->b->get('/api/v1/notifications')->assertJsonPath('unread_count', 0);
    $this->other->refresh();
    expect(Notification::query()->withoutGlobalScopes()->whereKey($theirs->id)->value('read_at'))->toBeNull(); // o de outra pessoa continua
});

it('não repete o aviso com a mesma chave para a mesma pessoa', function () {
    expect(avisar($this, $this->admin, 'DEMO único', 'k1'))->not->toBeNull()
        ->and(avisar($this, $this->admin, 'DEMO único', 'k1'))->toBeNull()
        ->and(avisar($this, $this->other, 'DEMO único', 'k1'))->not->toBeNull();
    $this->b->get('/api/v1/notifications')->assertJsonCount(1, 'data');
});

it('exige estar logado', function () {
    $this->getJson('/api/v1/notifications')->assertUnauthorized();
});

it('resume por dia as contas vencidas e a vencer, só para quem vê o Financeiro, sem repetir', function () {
    $co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $sup = $this->b->post('/api/v1/suppliers', ['company_uuid' => $co, 'type' => 'company', 'document_number' => '11222333000181', 'legal_name' => 'DEMO Fornecedor'])->json('data.uuid');
    foreach (['2026-12-01', '2026-12-05', '2026-12-30'] as $due) {
        $this->b->post('/api/v1/finance/payables', ['company_uuid' => $co, 'supplier_uuid' => $sup, 'description' => 'DEMO Cimento', 'amount' => '100.00', 'due_date' => $due])->assertCreated();
    }
    $viewer = Scenario::member($this->A, 'viewer');

    $this->artisan('viaobras:notifications:daily')->assertSuccessful();
    $this->artisan('viaobras:notifications:daily')->assertSuccessful();

    $this->b->get('/api/v1/notifications')->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Contas para acompanhar hoje')
        ->assertJsonPath('data.0.body', '1 conta a pagar vencida; 1 conta a pagar vence nos próximos 3 dias.')
        ->assertJsonPath('data.0.link', '/financeiro/lancamentos');
    expect($viewer->can('finance.view'))->toBeFalse();
    $bViewer = new Browser($this);
    $bViewer->login($viewer->email)->assertOk();
    $bViewer->get('/api/v1/notifications')->assertJsonCount(0, 'data');

    $this->travel(1)->days(); // dia seguinte: novo resumo
    $this->artisan('viaobras:notifications:daily')->assertSuccessful();
    $this->b->get('/api/v1/notifications')->assertJsonCount(2, 'data');
});

it('a rotina diária apaga só avisos lidos há mais de 90 dias', function () {
    $old = avisar($this, $this->admin, 'DEMO lido antigo');
    $recent = avisar($this, $this->admin, 'DEMO lido recente');
    $unread = avisar($this, $this->admin, 'DEMO não lido antigo');
    Notification::query()->withoutGlobalScopes()->whereKey($old->id)->update(['read_at' => now()->subDays(91)]);
    Notification::query()->withoutGlobalScopes()->whereKey($recent->id)->update(['read_at' => now()->subDays(10)]);
    Notification::query()->withoutGlobalScopes()->whereKey($unread->id)->update(['created_at' => now()->subDays(200)]);

    $this->artisan('viaobras:notifications:daily')->assertSuccessful();

    expect(Notification::query()->withoutGlobalScopes()->where('user_id', $this->admin->id)->pluck('title')->sort()->values()->all())->toBe(['DEMO lido recente', 'DEMO não lido antigo']);
});
