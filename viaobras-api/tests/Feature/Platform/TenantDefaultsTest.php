<?php

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Modules\Audit\AuditEvent;
use App\Modules\Platform\Services\TenantDefaults;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Dados básicos de organização nova: unidades de medida, categorias financeiras, EPIs e catálogo SINAPI. Só acrescenta
 * o que falta; nada que a organização já tenha é alterado.
 */

beforeEach(function () {
    RateLimiter::clear('login');
    Scenario::catalog();
    Mail::fake();
    $this->A = Scenario::tenant();
    $this->root = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);
    $this->b = new Browser($this);
    $this->b->login($this->root->email)->assertOk();
});

function criarOrganizacao($test, string $name = 'DEMO Construtora Nova'): Tenant
{
    $test->b->post('/api/v1/platform/organizations', ['name' => $name, 'admin_email' => 'dono@nova.test', 'plan' => 'start'])->assertCreated();

    return Tenant::query()->where('name', $name)->firstOrFail();
}

function contagens(Tenant $t): array
{
    return [
        'units' => DB::table('units_of_measure')->where('tenant_id', $t->id)->count(),
        'categories' => DB::table('financial_categories')->where('tenant_id', $t->id)->count(),
        'epis' => DB::table('epi_items')->where('tenant_id', $t->id)->count(),
        'reasons' => DB::table('absence_reasons')->where('tenant_id', $t->id)->count(),
        'titles' => DB::table('job_titles')->where('tenant_id', $t->id)->count(),
        'resources' => DB::table('resources')->where('tenant_id', $t->id)->count(),
    ];
}

/** Base de referência com 4 insumos (material, mão de obra, equipamento e serviço). */
function baseSinapi(string $regime, string $version = '2024-12'): int
{
    $source = DB::table('reference_sources')->where('code', 'SINAPI')->value('id') ?? DB::table('reference_sources')->insertGetId(['code' => 'SINAPI', 'name' => 'SINAPI']);
    $dataset = DB::table('reference_datasets')->insertGetId(['source_id' => $source, 'version' => $version, 'state' => 'MT', 'location_name' => 'CUIABA', 'charges_regime' => $regime, 'status' => 'active']);
    $un = DB::table('reference_units')->where('code', 'UN')->value('id') ?? DB::table('reference_units')->insertGetId(['code' => 'UN']);
    $h = DB::table('reference_units')->where('code', 'H')->value('id') ?? DB::table('reference_units')->insertGetId(['code' => 'H']);
    foreach ([['001', "DEMO Cimento {$regime} {$version}", 'material', $un, '35.50'], ['002', "DEMO Pedreiro {$regime} {$version}", 'labor', $h, '28.10'], ['003', "DEMO Betoneira {$regime} {$version}", 'equipment', $h, '4.20'], ['004', "DEMO Visita técnica {$regime} {$version}", 'service', $un, '90.00']] as [$code, $desc, $kind, $unit, $price]) {
        $id = DB::table('reference_resources')->insertGetId(['dataset_id' => $dataset, 'code' => $code, 'description' => $desc, 'unit_id' => $unit, 'kind' => $kind]);
        DB::table('reference_resource_prices')->insert(['resource_id' => $id, 'price' => $price]);
    }

    return $dataset;
}

it('a organização nova já nasce com as unidades, as categorias financeiras, os EPIs e os motivos de ausência', function () {
    $tenant = criarOrganizacao($this);

    expect(contagens($tenant))->toBe(['units' => 17, 'categories' => 47, 'epis' => 36, 'reasons' => 36, 'titles' => 49, 'resources' => 0])
        ->and(DB::table('financial_categories')->where('tenant_id', $tenant->id)->where('kind', 'income')->count())->toBe(8)
        ->and(DB::table('units_of_measure')->where('tenant_id', $tenant->id)->where('code', 'M2')->value('name'))->toBe('Metro quadrado')
        ->and(DB::table('epi_items')->where('tenant_id', $tenant->id)->where('name', 'Capacete de segurança')->value('unit'))->toBe('und')
        ->and((array) DB::table('absence_reasons')->where('tenant_id', $tenant->id)->where('name', 'Atestado médico')->first(['requires_document', 'excuses_absence']))->toBe(['requires_document' => 'yes', 'excuses_absence' => 'yes'])
        ->and((array) DB::table('absence_reasons')->where('tenant_id', $tenant->id)->where('name', 'Compensação de horas')->first(['requires_document', 'excuses_absence']))->toBe(['requires_document' => 'review', 'excuses_absence' => 'review']);

    $audit = AuditLog::query()->where('event', AuditEvent::TENANT_DEFAULTS_APPLIED)->where('tenant_id', $tenant->id)->sole();
    expect($audit->new_values)->toEqual(['units' => 17, 'categories' => 47, 'epis' => 36, 'absence_reasons' => 36, 'job_titles' => 49])->and($audit->user_id)->toBe($this->root->id);
});

it('copia o catálogo SINAPI da base mais recente com encargos desonerados, e só ela', function () {
    baseSinapi('without_relief', '2025-01');
    baseSinapi('with_relief', '2024-11');
    $recente = baseSinapi('with_relief', '2024-12');
    expect($recente)->toBeInt();

    $tenant = criarOrganizacao($this);

    expect(DB::table('resources')->where('tenant_id', $tenant->id)->orderBy('code')->pluck('name', 'code')->all())
        ->toBe(['001' => 'DEMO Cimento with_relief 2024-12', '002' => 'DEMO Pedreiro with_relief 2024-12', '003' => 'DEMO Betoneira with_relief 2024-12', '004' => 'DEMO Visita técnica with_relief 2024-12']);
    $cimento = DB::table('resources')->where('tenant_id', $tenant->id)->where('code', '001')->first();
    expect($cimento->price)->toBe('35.50')->and($cimento->notes)->toContain('desonerado')->and($cimento->kind)->toBe('material');
    // a unidade do insumo é a mesma da lista básica (nenhuma repetida)
    expect(DB::table('units_of_measure')->where('tenant_id', $tenant->id)->where('code', 'UN')->count())->toBe(1);
});

it('sem base de referência no servidor a organização é criada do mesmo jeito, só sem o catálogo', function () {
    $tenant = criarOrganizacao($this);

    expect(contagens($tenant)['resources'])->toBe(0)->and(contagens($tenant)['units'])->toBe(17);
    expect(app(TenantDefaults::class)->applyReferences($tenant))->toBeNull();
});

it('o comando completa organização antiga, é idempotente e não altera o que já existe nem as outras organizações', function () {
    baseSinapi('with_relief');
    $outra = Tenant::factory()->create(['name' => 'DEMO Outra']);
    DB::table('units_of_measure')->insert(['tenant_id' => $this->A->id, 'code' => 'KG', 'name' => 'Quilo do cliente', 'status' => 'active']);
    DB::table('financial_categories')->insert(['tenant_id' => $this->A->id, 'uuid' => (string) Str::uuid7(), 'name' => 'Aluguel', 'kind' => 'expense', 'status' => 'inactive']);
    DB::table('epi_items')->insert(['tenant_id' => $this->A->id, 'name' => 'CAPACETE DE SEGURANÇA', 'unit' => 'par', 'status' => 'active']);
    DB::table('job_titles')->insert(['tenant_id' => $this->A->id, 'name' => 'PEDREIRO', 'status' => 'inactive']);
    DB::table('absence_reasons')->insert(['tenant_id' => $this->A->id, 'name' => 'Férias', 'requires_document' => 'no', 'excuses_absence' => 'no', 'status' => 'inactive']);

    expect(Artisan::call('viaobras:tenant:seed-defaults', ['slug' => $this->A->slug]))->toBe(0);
    expect(contagens($this->A))->toBe(['units' => 17, 'categories' => 47, 'epis' => 36, 'reasons' => 36, 'titles' => 49, 'resources' => 4]);

    // o que o cliente já tinha continua como estava (nada renomeado, reativado nem duplicado)
    expect(DB::table('units_of_measure')->where('tenant_id', $this->A->id)->where('code', 'KG')->value('name'))->toBe('Quilo do cliente')
        ->and(DB::table('financial_categories')->where('tenant_id', $this->A->id)->where('name', 'Aluguel')->value('status'))->toBe('inactive')
        ->and(DB::table('epi_items')->where('tenant_id', $this->A->id)->whereRaw('LOWER(name) = ?', ['capacete de segurança'])->value('unit'))->toBe('par')
        ->and(DB::table('job_titles')->where('tenant_id', $this->A->id)->whereRaw('LOWER(name) = ?', ['pedreiro'])->pluck('status')->all())->toBe(['inactive'])
        ->and((array) DB::table('absence_reasons')->where('tenant_id', $this->A->id)->where('name', 'Férias')->first(['requires_document', 'excuses_absence', 'status']))->toBe(['requires_document' => 'no', 'excuses_absence' => 'no', 'status' => 'inactive']);
    expect(contagens($outra))->toBe(['units' => 0, 'categories' => 0, 'epis' => 0, 'reasons' => 0, 'titles' => 0, 'resources' => 0]);

    Artisan::call('viaobras:tenant:seed-defaults', ['slug' => $this->A->slug]);
    expect(contagens($this->A))->toBe(['units' => 17, 'categories' => 47, 'epis' => 36, 'reasons' => 36, 'titles' => 49, 'resources' => 4])
        ->and(AuditLog::query()->where('event', AuditEvent::TENANT_DEFAULTS_APPLIED)->where('tenant_id', $this->A->id)->count())->toBe(1);
});

it('o comando aceita --no-references e recusa organização que não existe', function () {
    baseSinapi('with_relief');

    expect(Artisan::call('viaobras:tenant:seed-defaults', ['slug' => 'nao-existe']))->toBe(1);
    expect(Artisan::call('viaobras:tenant:seed-defaults', ['slug' => $this->A->slug, '--no-references' => true]))->toBe(0);
    expect(contagens($this->A)['resources'])->toBe(0)->and(contagens($this->A)['categories'])->toBe(47)->and(contagens($this->A)['reasons'])->toBe(36);
});

it('o copiador de insumos continua com o mesmo comportamento no comando antigo', function () {
    $dataset = baseSinapi('with_relief');
    Artisan::call('viaobras:catalog:copy-references', ['--tenant' => $this->A->id, '--user' => $this->root->id, '--dataset' => $dataset, '--kinds' => 'material,labor']);
    expect(contagens($this->A)['resources'])->toBe(2)->and(contagens($this->A)['units'])->toBe(2);

    Artisan::call('viaobras:catalog:copy-references', ['--tenant' => $this->A->id, '--user' => $this->root->id, '--dataset' => $dataset, '--kinds' => 'material,labor', '--dry-run' => true]);
    expect(contagens($this->A)['resources'])->toBe(2);
});
