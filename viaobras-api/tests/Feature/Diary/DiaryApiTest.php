<?php

use App\Models\UserProjectAccess;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/*
 * Fase 6C, etapa 2 — API do RDO (FASE6C_MODELO.md, D-P139…D-P149): preenchimento, filtros, permissões somadas ao
 * acesso por obra, isolamento entre organizações, fotos e indicadores da obra. Dados "DEMO".
 */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    RateLimiter::clear('login');
    Storage::fake((string) config('viaobras.documents.disk'));
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
});

/** Navegador de um usuário com um papel só com as permissões dadas e (opcional) acesso à obra no nível dado. */
function diaryUser(object $t, array $permissions, ?string $level = 'edit'): Browser
{
    static $n = 0;
    $role = 'demo-diary-'.(++$n);
    Concerns::role($t->A, $role, ['projects.view', ...$permissions]);
    $user = Scenario::member($t->A, $role);

    if ($level !== null) {
        app(TenantContext::class)->run($t->A, function () use ($t, $user, $level): void {
            $access = new UserProjectAccess;
            $access->forceFill(['user_id' => $user->id, 'access_level' => $level, 'granted_by' => $t->admin->id,
                'project_id' => DB::table('projects')->where('uuid', $t->obra)->value('id')])->save();
        });
    }

    $browser = new Browser($t);
    $browser->login($user->email)->assertOk();

    return $browser;
}

function diaryPost(object $t, ?Browser $as = null, array $extra = []): string
{
    return ($as ?? $t->b)->post('/api/v1/diaries', ['project_uuid' => $t->obra, 'date' => '2026-12-03', ...$extra])
        ->assertCreated()->json('data.uuid');
}

function diaryAct(Browser $as, string $uuid, string $action, array $data = [])
{
    return $as->post("/api/v1/diaries/{$uuid}/workflow/{$action}", $data);
}

/** Envia uma foto por multipart (o Browser só manda JSON). */
function diaryUpload(object $t, Browser $as, string $uuid, ?UploadedFile $file = null)
{
    return $as->request('POST', "/api/v1/diaries/{$uuid}/photos", ['file' => $file ?? UploadedFile::fake()->image('foto.jpg', 40, 30)]);
}

function diaryScheduleTask(object $t): int
{
    $url = "/api/v1/projects/{$t->obra}/schedule";
    $t->b->post($url, ['origin' => 'blank'])->assertCreated();

    return $t->b->post("{$url}/tasks", ['name' => 'DEMO Contrapiso', 'planned_start' => '2026-11-02', 'duration_days' => 3])
        ->assertCreated()->json('data.tasks.0.id');
}

it('preenche os blocos, mostra o detalhe com cabeçalho e vizinhos, e lista com filtros', function () {
    $employee = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Ana'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $employee, 'started_on' => '2026-03-02'])->assertSuccessful();
    $task = diaryScheduleTask($this);
    $earlier = diaryPost($this, extra: ['date' => '2026-12-01']);

    $uuid = diaryPost($this, extra: [
        'weather_morning' => 'rain', 'workable_morning' => false,
        'productive_hours' => [['start' => '13:00', 'end' => '17:00']],
        'labor' => [['employee_uuid' => $employee, 'hours' => 4.5]],
        'equipment' => [['description' => 'DEMO Andaime']],
        'activities' => [['task_id' => $task, 'status' => 'executed', 'mode' => 'percent', 'percent' => 25]],
        'materials' => [['movement' => 'used', 'description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => 2]],
        'occurrences' => [['kind' => 'occurrence', 'description' => 'DEMO falta de água']],
        'visits' => [['visitor_name' => 'DEMO Fiscal', 'arrived_at' => '14:00', 'left_at' => '15:00']],
    ]);

    $this->b->get("/api/v1/diaries/{$uuid}")->assertOk()
        ->assertJsonPath('data.number', 2)->assertJsonPath('data.status', 'draft')->assertJsonPath('data.weather_morning', 'rain')
        ->assertJsonPath('data.workable_morning', false)->assertJsonPath('data.labor.0.employee_uuid', $employee)
        ->assertJsonPath('data.labor.0.description', 'DEMO Ana')->assertJsonPath('data.labor.0.hours', '4.50')
        ->assertJsonPath('data.activities.0.percent', '25.00')->assertJsonPath('data.materials.0.quantity', '2.0000')
        ->assertJsonPath('data.visits.0.arrived_at', '14:00')->assertJsonPath('data.header.start_date', '2026-03-02')
        ->assertJsonPath('data.previous.uuid', $earlier)->assertJsonPath('data.next', null)
        ->assertJsonPath('data.abilities', ['edit' => true, 'delete' => true, 'actions' => ['submit']]);

    $this->b->get("/api/v1/diaries?project_uuid={$this->obra}&from=2026-12-02")->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.uuid', $uuid);
    $this->b->get('/api/v1/diaries?status=approved')->assertJsonPath('meta.total', 0);
});

it('entrega as listas do formulário a quem não tem acesso aos cadastros, sem fornecedores nem solicitações', function () {
    $employee = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Ana', 'document_number' => '52998224725'])->json('data.uuid');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $employee, 'started_on' => '2026-03-02'])->assertSuccessful();
    $this->b->post('/api/v1/suppliers', ['company_uuid' => $this->co, 'type' => 'company', 'legal_name' => 'DEMO Fornecedor', 'document_number' => '11444777000161'])->assertCreated();
    $task = diaryScheduleTask($this);

    diaryUser($this, ['diary.view', 'diary.manage'])->get("/api/v1/diaries/options?project_uuid={$this->obra}&date=2026-12-03")->assertOk()
        ->assertJsonPath('data.team', [['uuid' => $employee, 'name' => 'DEMO Ana']])
        ->assertJsonPath('data.tasks.0.id', $task)->assertJsonPath('data.suppliers', [])->assertJsonPath('data.request_items', []);
});

it('aceita fornecedor da empresa da obra no material recebido e recusa o de outra empresa', function () {
    $supplier = fn (string $company) => $this->b->post('/api/v1/suppliers', ['company_uuid' => $company, 'type' => 'company', 'legal_name' => 'DEMO Fornecedor', 'document_number' => '11444777000161', 'trade_name' => 'DEMO Depósito'])->assertCreated()->json('data.uuid');
    $other = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Outra', 'document_number' => '19131243000197'])->assertCreated()->json('data.uuid');
    $material = fn (string $uuid) => [['movement' => 'received', 'description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => 1, 'supplier_uuid' => $uuid]];
    $uuid = diaryPost($this);

    $this->b->put("/api/v1/diaries/{$uuid}", ['materials' => $material($supplier($other))])->assertUnprocessable();
    $mine = $supplier($this->co);
    $this->b->put("/api/v1/diaries/{$uuid}", ['materials' => $material($mine)])->assertOk()
        ->assertJsonPath('data.materials.0.supplier', ['uuid' => $mine, 'name' => 'DEMO Depósito']);
    $this->b->get("/api/v1/diaries/options?project_uuid={$this->obra}&date=2026-12-03")
        ->assertJsonPath('data.suppliers', [['uuid' => $mine, 'name' => 'DEMO Depósito']]);
});

it('exige permissão da ação somada ao acesso de edição na obra', function () {
    $writer = diaryUser($this, ['diary.view', 'diary.manage']);
    $approver = diaryUser($this, ['diary.view', 'diary.approve']);
    $readOnlyAccess = diaryUser($this, ['diary.view', 'diary.manage', 'diary.approve'], level: 'view');
    $uuid = diaryPost($this, $writer);

    $readOnlyAccess->get("/api/v1/diaries/{$uuid}")->assertOk()->assertJsonPath('data.abilities.edit', false)->assertJsonPath('data.abilities.actions', []);
    $readOnlyAccess->put("/api/v1/diaries/{$uuid}", ['notes' => 'DEMO'])->assertForbidden();
    $readOnlyAccess->post('/api/v1/diaries', ['project_uuid' => $this->obra, 'date' => '2026-12-02'])->assertForbidden();
    $approver->put("/api/v1/diaries/{$uuid}", ['notes' => 'DEMO'])->assertForbidden();
    diaryAct($approver, $uuid, 'submit')->assertForbidden();
    diaryAct($writer, $uuid, 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
    diaryAct($writer, $uuid, 'approve')->assertForbidden();

    $approver->get('/api/v1/diaries/summary')->assertJsonPath('data.awaiting_my_approval', 1);
    $writer->get('/api/v1/diaries/summary')->assertJsonPath('data.awaiting_my_approval', 0);
    diaryAct($approver, $uuid, 'send_back')->assertUnprocessable();
    diaryAct($approver, $uuid, 'send_back', ['reason' => 'DEMO ajustar'])->assertOk()->assertJsonPath('data.history.1.reason', 'DEMO ajustar');
});

it('recusa com 403 quem não tem diary.view e responde 404 para quem não vê a obra', function () {
    $uuid = diaryPost($this);

    diaryUser($this, [])->get('/api/v1/diaries')->assertForbidden();

    $outsider = diaryUser($this, ['diary.view', 'diary.manage', 'diary.approve'], level: null);
    $outsider->get('/api/v1/diaries')->assertOk()->assertJsonPath('meta.total', 0);
    $outsider->get("/api/v1/diaries/{$uuid}")->assertNotFound();
    $outsider->post('/api/v1/diaries', ['project_uuid' => $this->obra, 'date' => '2026-12-02'])->assertNotFound();
    $outsider->get("/api/v1/diaries/options?project_uuid={$this->obra}&date=2026-12-03")->assertNotFound();
    diaryAct($outsider, $uuid, 'submit')->assertNotFound();
});

it('não mostra nem altera RDO de outra organização', function () {
    $uuid = diaryPost($this);
    $other = Scenario::tenant();
    $stranger = new Browser($this);
    $stranger->login(Scenario::member($other, 'admin')->email)->assertOk();

    $stranger->get('/api/v1/diaries')->assertOk()->assertJsonPath('meta.total', 0);
    $stranger->get("/api/v1/diaries/{$uuid}")->assertNotFound();
    $stranger->delete("/api/v1/diaries/{$uuid}")->assertNotFound();
    $stranger->post('/api/v1/diaries', ['project_uuid' => $this->obra, 'date' => '2026-12-02'])->assertUnprocessable()
        ->assertJsonPath('error.details.project_uuid.0', fn ($message) => is_string($message));
});

it('exige a permissão do catálogo para ligar material novo, mas deixa reenviar o que já está no RDO', function () {
    $unit = $this->b->post('/api/v1/units', ['code' => 'SC', 'name' => 'saco'])->json('data.id');
    $cement = $this->b->post('/api/v1/resources', ['kind' => 'material', 'name' => 'DEMO Cimento', 'unit_id' => $unit, 'price' => '36.00'])->json('data.uuid');
    $writer = diaryUser($this, ['diary.view', 'diary.manage']);
    $material = ['movement' => 'used', 'resource_uuid' => $cement, 'quantity' => 3];
    $uuid = diaryPost($this, $writer);

    $writer->put("/api/v1/diaries/{$uuid}", ['materials' => [$material]])->assertForbidden();
    $this->b->put("/api/v1/diaries/{$uuid}", ['materials' => [$material]])->assertOk();
    $writer->put("/api/v1/diaries/{$uuid}", ['materials' => [[...$material, 'quantity' => 5]]])->assertOk()
        ->assertJsonPath('data.materials.0.quantity', '5.0000');
});

it('mostra a prévia e aprova somando o avanço ao cronograma', function () {
    $task = diaryScheduleTask($this);
    $uuid = diaryPost($this, extra: ['activities' => [['task_id' => $task, 'status' => 'executed', 'mode' => 'percent', 'percent' => 40]]]);
    diaryAct($this->b, $uuid, 'submit')->assertOk();

    $this->b->get("/api/v1/diaries/{$uuid}/progress-preview")->assertOk()->assertJsonPath('data.0.to', '40.00');
    diaryAct($this->b, $uuid, 'approve')->assertOk()->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by_author', true)->assertJsonPath('progress.0.applied', '40.00')
        ->assertJsonPath('data.activities.0.applied_percent', '40.00');
    $this->b->get("/api/v1/projects/{$this->obra}/schedule")->assertJsonPath('data.tasks.0.percent', '40.00');
});

it('envia, abre e remove foto só com a permissão do RDO, em documento restrito', function () {
    $writer = diaryUser($this, ['diary.view', 'diary.manage']);
    $uuid = diaryPost($this, $writer);

    $photo = diaryUpload($this, $writer, $uuid)->assertCreated()->assertJsonPath('data.mime_type', 'image/jpeg')->json('data.uuid');

    $writer->get("/api/v1/diaries/{$uuid}")->assertJsonPath('data.photos_count', 1);
    $writer->get("/api/v1/diaries/{$uuid}/photos")->assertJsonPath('data.0.uuid', $photo);
    $writer->post("/api/v1/diaries/{$uuid}/photos/{$photo}/url")->assertOk()->assertJsonPath('data.url', fn ($url) => is_string($url));
    expect(DB::table('documents')->where('uuid', $photo)->value('visibility'))->toBe('restricted');

    $writer->delete("/api/v1/diaries/{$uuid}/photos/{$photo}")->assertNoContent();
    $writer->get("/api/v1/diaries/{$uuid}/photos")->assertJsonPath('data', []);
    expect(DB::table('documents')->where('uuid', $photo)->value('status'))->toBe('archived');
});

it('só aceita imagem, limita a 30 fotos e não muda foto de RDO já enviado', function () {
    $uuid = diaryPost($this);
    diaryUpload($this, $this->b, $uuid, UploadedFile::fake()->createWithContent('doc.jpg', '%PDF-1.4 DEMO'))->assertUnprocessable()
        ->assertJsonPath('error.code', 'invalid_file_type');
    $photo = diaryUpload($this, $this->b, $uuid)->assertCreated()->json('data.uuid');
    foreach (range(2, 30) as $ignored) {
        diaryUpload($this, $this->b, $uuid)->assertCreated();
    }
    diaryUpload($this, $this->b, $uuid)->assertUnprocessable();

    diaryAct($this->b, $uuid, 'submit')->assertOk();

    diaryUpload($this, $this->b, $uuid)->assertUnprocessable();
    $this->b->delete("/api/v1/diaries/{$uuid}/photos/{$photo}")->assertUnprocessable();
    // nem pelas rotas de Documentos
    $link = DB::table('document_links')->where('linkable_type', 'construction_diary')
        ->where('document_id', DB::table('documents')->where('uuid', $photo)->value('id'))->value('id');
    $this->b->delete("/api/v1/documents/{$photo}/links/{$link}")->assertConflict();
});

it('mostra RDOs criados e atividades atrasadas só a quem tem a permissão de cada um', function () {
    diaryScheduleTask($this); // termina em novembro, sem avanço
    diaryPost($this);

    $this->b->get("/api/v1/projects/{$this->obra}")->assertOk()->assertJsonPath('data.diaries_count', 1)->assertJsonPath('data.late_tasks', 1);
    $this->b->get('/api/v1/projects')->assertJsonPath('data.0.diaries_count', 1)->assertJsonPath('data.0.late_tasks', 1);

    diaryUser($this, [], level: 'view')->get("/api/v1/projects/{$this->obra}")->assertOk()
        ->assertJsonMissingPath('data.diaries_count')->assertJsonMissingPath('data.late_tasks');
});

it('lança ausências com a justificativa do controle diário do RH e a congela no envio', function () {
    $ana = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Ana'])->assertCreated()->json('data.uuid');
    $atestado = $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Atestado'])->assertCreated()->json('data.id');
    $folga = $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Folga'])->assertCreated()->json('data.id');

    $uuid = diaryPost($this, extra: ['absences' => [['employee_uuid' => $ana, 'absence_reason_id' => $atestado, 'note' => 'DEMO avisou cedo']]]);

    $this->b->get("/api/v1/diaries/{$uuid}")->assertOk()
        ->assertJsonPath('data.absences.0.description', 'DEMO Ana')->assertJsonPath('data.absences.0.reason_name', 'DEMO Atestado')
        ->assertJsonPath('data.absences.0.note', 'DEMO avisou cedo');
    $this->b->get('/api/v1/hr/attendance?date=2026-12-03')->assertOk()
        ->assertJsonPath('data.0.absence_reason_id', $atestado)->assertJsonPath('data.0.note', 'DEMO avisou cedo');

    // no rascunho, o que o RH mudar aparece no RDO; a observação do RH não é trazida
    $this->b->request('PUT', '/api/v1/hr/attendance', ['employee_uuid' => $ana, 'date' => '2026-12-03', 'absence_reason_id' => $folga, 'note' => 'DEMO só do RH'])->assertOk();
    $this->b->get("/api/v1/diaries/{$uuid}")->assertJsonPath('data.absences.0.reason_name', 'DEMO Folga')
        ->assertJsonPath('data.absences.0.note', 'DEMO avisou cedo');

    diaryAct($this->b, $uuid, 'submit')->assertOk();
    $this->b->request('PUT', '/api/v1/hr/attendance', ['employee_uuid' => $ana, 'date' => '2026-12-03', 'absence_reason_id' => $atestado])->assertOk();
    $this->b->get("/api/v1/diaries/{$uuid}")->assertJsonPath('data.absences.0.reason_name', 'DEMO Folga');
});

it('não aceita o mesmo funcionário em mão de obra e em ausências', function () {
    $ana = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Ana'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/projects/{$this->obra}/members", ['employee_uuid' => $ana, 'started_on' => '2026-03-02'])->assertSuccessful();
    $uuid = diaryPost($this, extra: ['labor' => [['employee_uuid' => $ana]]]);

    $this->b->request('PUT', "/api/v1/diaries/{$uuid}", ['absences' => [['employee_uuid' => $ana]]])->assertStatus(422);

    $this->b->get("/api/v1/diaries/{$uuid}")->assertJsonCount(0, 'data.absences');
});
