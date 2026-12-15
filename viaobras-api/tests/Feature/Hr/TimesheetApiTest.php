<?php

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Concerns;
use Tests\Support\Scenario;

/* Relatório de efetivos a partir do RDO: diárias, horas, hora extra, valores, permissões e isolamento. Dados "DEMO". */

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->project = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $this->employee = $this->b->post('/api/v1/employees', ['company_uuid' => $this->co, 'name' => 'DEMO Pedreiro', 'document_number' => '52998224725'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/projects/{$this->project}/members", ['employee_uuid' => $this->employee, 'started_on' => '2026-03-02'])->assertSuccessful();
});

function workedDay(object $t, string $date, string $hours, bool $submit = true): void
{
    $diary = $t->b->post('/api/v1/diaries', ['project_uuid' => $t->project, 'date' => $date])->assertCreated()->json('data.uuid');
    $t->b->put("/api/v1/diaries/{$diary}", ['labor' => [['employee_uuid' => $t->employee, 'hours' => $hours]]])->assertOk();
    if ($submit) {
        $t->b->post("/api/v1/diaries/{$diary}/workflow/submit")->assertOk();
    }
}

it('soma diárias, horas extras e valores a partir dos RDOs enviados', function () {
    $this->b->put("/api/v1/employees/{$this->employee}", ['daily_rate' => '150.00', 'overtime_rate' => '30.00'])->assertOk();
    workedDay($this, '2026-12-01', '10');
    workedDay($this, '2026-12-02', '8');
    workedDay($this, '2026-12-03', '8', submit: false); // rascunho não conta

    $this->b->get('/api/v1/hr/timesheet?from=2026-12-01&to=2026-12-31')->assertOk()
        ->assertJsonPath('data.employees.0.days', 2)
        ->assertJsonPath('data.employees.0.hours', '18.00')
        ->assertJsonPath('data.employees.0.overtime_hours', '2.00')
        ->assertJsonPath('data.employees.0.base', '300.00')
        ->assertJsonPath('data.employees.0.overtime', '60.00')
        ->assertJsonPath('data.employees.0.total', '360.00')
        ->assertJsonPath('data.projects.0.total', '360.00')
        ->assertJsonCount(2, 'data.daily');
});

it('exige permissão de RH, não expõe salário no cadastro e não vê outra organização', function () {
    $this->b->put("/api/v1/employees/{$this->employee}", ['daily_rate' => '150.00', 'overtime_rate' => null])->assertOk();
    $this->b->get("/api/v1/employees/{$this->employee}")->assertOk()->assertJsonPath('data.daily_rate', '150.00');

    // quem só consulta funcionários não vê salário, banco nem dados complementares
    $viewer = Scenario::member($this->A, 'member');
    app(TenantContext::class)->run($this->A, fn () => $viewer->givePermissionTo('employees.view'), $viewer);
    $consulta = new Browser($this);
    $consulta->login($viewer->email)->assertOk();
    $consulta->get("/api/v1/employees/{$this->employee}")->assertOk()->assertJsonMissingPath('data.daily_rate')->assertJsonMissingPath('data.rg');

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get('/api/v1/hr/timesheet?from=2026-12-01&to=2026-12-31')->assertForbidden();

    $other = new Browser($this);
    $other->login(Scenario::member(Scenario::tenant(), 'admin')->email)->assertOk();
    $other->put("/api/v1/employees/{$this->employee}", ['daily_rate' => '1.00', 'overtime_rate' => null])->assertNotFound();
});

it('cadastra EPI e justificativa de ausência e separa ativos de demitidos na admissão', function () {
    $this->b->post('/api/v1/epi-items', ['name' => 'DEMO Bota'])->assertCreated()->assertJsonPath('data.unit', 'und');
    $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Atestado médico', 'requires_document' => 'yes', 'notes' => 'DEMO'])
        ->assertCreated()->assertJsonPath('data.requires_document', 'yes')->assertJsonPath('data.excuses_absence', 'review');
    $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Outra', 'excuses_absence' => 'talvez'])->assertUnprocessable();
    $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Atestado médico'])->assertUnprocessable();

    $this->b->put("/api/v1/employees/{$this->employee}", ['admission_status' => 'in_progress', 'documentation_status' => 'regular'])->assertOk();
    $this->b->get('/api/v1/employees?employment=active')->assertJsonPath('data.0.admission_status', 'in_progress');
    $this->b->put("/api/v1/employees/{$this->employee}", ['terminated_at' => '2026-12-09'])->assertOk();
    $this->b->get('/api/v1/employees?employment=active')->assertJsonPath('meta.total', 0);
    $this->b->get('/api/v1/employees?employment=dismissed')->assertJsonPath('meta.total', 1);
});

it('mantém a ficha de documentos do funcionário e liga arquivos só para quem administra funcionários', function () {
    $url = "/api/v1/employees/{$this->employee}/checklist";
    $this->b->get($url)->assertOk()->assertJsonCount(23, 'data')->assertJsonPath('data.0.name', 'RG')->assertJsonPath('data.0.id', null);

    $id = $this->b->put($url, ['name' => 'RG', 'description' => 'DEMO 123', 'expires_at' => '2026-01-01', 'checked' => true])->assertOk()->json('data.id');
    $this->b->put($url, ['name' => 'RG', 'description' => 'DEMO 456'])->assertOk()->assertJsonPath('data.id', $id);
    $this->b->put($url, ['name' => 'DEMO Crachá'])->assertOk();
    $this->b->get($url)->assertJsonCount(24, 'data')
        ->assertJsonPath('data.0.description', 'DEMO 456')
        ->assertJsonPath('data.0.checked', true)
        ->assertJsonPath('data.0.expired', true);

    $doc = $this->b->post('/api/v1/documents', ['title' => 'DEMO RG', 'visibility' => 'restricted'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/documents/{$doc}/links", ['linkable_type' => 'employee_document', 'linkable_key' => (string) $id])->assertCreated();
    $this->b->get($url)->assertJsonPath('data.0.files_count', 1);

    // não se aplica à pessoa: sai da ficha e pode voltar
    $this->b->put($url, ['name' => 'PIS', 'removed' => true])->assertOk();
    $this->b->get($url)->assertJsonPath('data.13.name', 'PIS')->assertJsonPath('data.13.removed', true);

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get($url)->assertForbidden();

    $this->b->delete("{$url}/{$id}")->assertNoContent();
    $this->b->get($url)->assertJsonPath('data.0.id', null)->assertJsonPath('data.0.files_count', 0);
});

it('mostra presentes e ausentes do dia e guarda justificativa, observação e anexo', function () {
    workedDay($this, '2026-12-02', '8', submit: false);
    $reason = $this->b->post('/api/v1/absence-reasons', ['name' => 'DEMO Atestado'])->assertCreated()->json('data.id');

    $this->b->get('/api/v1/hr/attendance?date=2026-12-02')->assertOk()->assertJsonPath('data.0.projects.0', 'DEMO Obra');
    $this->b->get('/api/v1/hr/attendance?date=2026-12-03')->assertOk()->assertJsonPath('data.0.projects', [])->assertJsonPath('data.0.id', null);

    $day = ['employee_uuid' => $this->employee, 'date' => '2026-12-03'];
    $id = $this->b->put('/api/v1/hr/attendance', [...$day, 'absence_reason_id' => $reason])->assertOk()->json('data.id');
    $this->b->put('/api/v1/hr/attendance', [...$day, 'note' => 'DEMO consulta'])->assertOk()->assertJsonPath('data.id', $id);
    $doc = $this->b->post('/api/v1/documents', ['title' => 'DEMO atestado', 'visibility' => 'restricted'])->assertCreated()->json('data.uuid');
    $this->b->post("/api/v1/documents/{$doc}/links", ['linkable_type' => 'employee_attendance', 'linkable_key' => (string) $id])->assertCreated();

    $this->b->get('/api/v1/hr/attendance?date=2026-12-03')
        ->assertJsonPath('data.0.absence_reason_id', $reason)
        ->assertJsonPath('data.0.note', 'DEMO consulta')
        ->assertJsonPath('data.0.files_count', 1);

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get('/api/v1/hr/attendance?date=2026-12-03')->assertForbidden();

    $this->b->delete("/api/v1/hr/attendance/{$id}")->assertNoContent();
    $this->b->get('/api/v1/hr/attendance?date=2026-12-03')->assertJsonPath('data.0.id', null);
});

it('monta a folha de ponto do mês com as horas extras', function () {
    $day = ['employee_uuid' => $this->employee, 'date' => '2026-12-09'];
    $this->b->put('/api/v1/hr/punches', [...$day, 'start_1' => '07:00', 'end_1' => '12:00', 'start_2' => '13:00', 'end_2' => '17:30'])->assertOk();
    $this->b->put('/api/v1/hr/punches', [...$day, 'note' => 'DEMO hora a mais'])->assertOk();

    $this->b->get("/api/v1/hr/punches?employee_uuid={$this->employee}&month=2026-12")->assertOk()
        ->assertJsonCount(31, 'data.days')
        ->assertJsonPath('data.days.8.start_1', '07:00')
        ->assertJsonPath('data.days.8.note', 'DEMO hora a mais')
        ->assertJsonPath('data.days.8.worked_minutes', 570)
        ->assertJsonPath('data.overtime_minutes', 90)
        ->assertJsonPath('data.company.name', 'DEMO Construtora');
});

it('cria o pagamento dividido por obra, finaliza e cancela', function () {
    $item = ['employee_uuid' => $this->employee, 'amount' => '500.00'];
    $body = ['paid_on' => '2026-12-10', 'competence' => '2026-12', 'type' => 'payroll'];

    $this->b->post('/api/v1/hr/payments', [...$body, 'items' => [[...$item, 'allocations' => [['project_uuid' => $this->project, 'amount' => '300.00']]]]])->assertStatus(422);
    $this->b->get('/api/v1/hr/payments')->assertJsonCount(0, 'data');

    $uuid = $this->b->post('/api/v1/hr/payments', [...$body, 'items' => [[...$item, 'allocations' => [['project_uuid' => $this->project, 'amount' => '500.00']]]]])->assertCreated()->json('data.uuid');
    $this->b->get('/api/v1/hr/payments/by-employee?competence=2026-12')->assertJsonCount(0, 'data');

    $this->b->post("/api/v1/hr/payments/{$uuid}/finalize")->assertNoContent();
    $this->b->post("/api/v1/hr/payments/{$uuid}/finalize")->assertStatus(409);
    $this->b->get('/api/v1/hr/payments')->assertJsonPath('data.0.status', 'finalized')->assertJsonPath('data.0.total', '500.00');
    $this->b->get("/api/v1/hr/payments/{$uuid}")->assertJsonPath('data.items.0.allocations.0.project', 'DEMO Obra');
    $this->b->get('/api/v1/hr/payments/by-employee?competence=2026-12')->assertJsonPath('data.0.values.payroll', '500.00');
    $this->b->get('/api/v1/hr/payments/prefill?competence=2026-12')->assertOk()->assertJsonPath('data.employees.0.name', 'DEMO Pedreiro');

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get('/api/v1/hr/payments')->assertForbidden();

    // finalizado vira conta a pagar do funcionário, na obra e na categoria
    $title = $this->b->get('/api/v1/finance/payables')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.party.name', 'DEMO Pedreiro')
        ->assertJsonPath('data.0.project.name', 'DEMO Obra')
        ->assertJsonPath('data.0.category.name', 'Folha de pagamento')
        ->assertJsonPath('data.0.amount', '500.00')
        ->assertJsonPath('data.0.from_hr', true)
        ->assertJsonPath('data.0.hr_payment_uuid', $uuid)
        ->json('data.0.uuid');
    $this->b->post("/api/v1/finance/payables/{$title}/cancel", ['reason' => 'DEMO'])->assertStatus(422);

    $this->b->delete("/api/v1/hr/payments/{$uuid}")->assertStatus(409); // só o cancelado sai

    $this->b->post("/api/v1/hr/payments/{$uuid}/cancel")->assertNoContent();
    $this->b->get("/api/v1/finance/payables/{$title}")->assertJsonPath('data.status', 'canceled');
    $this->b->get('/api/v1/hr/payments/by-employee?competence=2026-12')->assertJsonCount(0, 'data');

    $member->delete("/api/v1/hr/payments/{$uuid}")->assertForbidden();
    $this->b->delete("/api/v1/hr/payments/{$uuid}")->assertNoContent();
    $this->b->get('/api/v1/hr/payments')->assertJsonCount(0, 'data');
    $this->b->get("/api/v1/hr/payments/{$uuid}")->assertNotFound();
    // a conta cancelada continua no Financeiro, sem o atalho para o pagamento excluído
    $this->b->get("/api/v1/finance/payables/{$title}")->assertOk()->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.hr_payment_uuid', null);
});

it('guarda pastas de documentos, marca a vencida, duplica e apaga', function () {
    $uuid = $this->b->post('/api/v1/hr/folders', ['name' => 'DEMO Documentação'])->assertCreated()->json('data.uuid');
    $this->b->post('/api/v1/hr/folders', ['name' => 'DEMO Documentação'])->assertUnprocessable();
    $file = $this->b->post("/api/v1/hr/folders/{$uuid}/files", ['name' => 'DEMO Contrato', 'expires_at' => '2026-12-31'])->assertCreated()->json('data.id');
    $this->b->get('/api/v1/hr/folders')->assertJsonPath('data.0.expired', false);

    $this->b->put("/api/v1/hr/folders/{$uuid}/files/{$file}", ['expires_at' => '2026-12-09', 'description' => 'obs'])->assertOk();
    $this->b->get('/api/v1/hr/folders')->assertJsonPath('data.0.expired', true);

    $copy = $this->b->post("/api/v1/hr/folders/{$uuid}/duplicate")->assertCreated()->json('data.uuid');
    $this->b->get("/api/v1/hr/folders/{$copy}")->assertJsonPath('data.name', 'DEMO Documentação (cópia)')->assertJsonPath('data.files.0.description', 'obs');

    $member = new Browser($this);
    $member->login(Scenario::member($this->A, 'member')->email)->assertOk();
    $member->get('/api/v1/hr/folders')->assertForbidden();

    $this->b->delete("/api/v1/hr/folders/{$uuid}")->assertNoContent();
    $this->b->get('/api/v1/hr/folders')->assertJsonCount(1, 'data');
});

it('conta as faltas do mês, desconta do salário e paga a diária da abonada', function () {
    $this->b->put("/api/v1/employees/{$this->employee}", ['base_salary' => '3000.00', 'daily_rate' => '150.00'])->assertOk();
    $reason = fn (string $name, string $excuses) => $this->b->post('/api/v1/absence-reasons', ['name' => $name, 'excuses_absence' => $excuses])->assertCreated()->json('data.id');
    $absent = fn (string $date, int $id) => $this->b->put('/api/v1/hr/attendance', ['employee_uuid' => $this->employee, 'date' => $date, 'absence_reason_id' => $id])->assertOk();
    $diaryAbsent = function (string $date, bool $submit) {
        $diary = $this->b->post('/api/v1/diaries', ['project_uuid' => $this->project, 'date' => $date, 'absences' => [['employee_uuid' => $this->employee]]])->assertCreated()->json('data.uuid');
        if ($submit) {
            $this->b->post("/api/v1/diaries/{$diary}/workflow/submit")->assertOk();
        }
    };
    $atestado = $reason('DEMO Atestado', 'yes');
    $injustificada = $reason('DEMO Injustificada', 'no');

    workedDay($this, '2026-12-01', '8');
    $absent('2026-12-01', $injustificada); // trabalhou: não é falta
    $absent('2026-12-02', $atestado);
    $absent('2026-12-03', $injustificada);
    $absent('2026-12-04', $reason('DEMO Pessoal', 'review'));
    $diaryAbsent('2026-12-07', submit: true); // sem justificativa
    $diaryAbsent('2026-12-08', submit: false); // rascunho não conta

    $this->b->get('/api/v1/hr/payments/prefill?competence=2026-12')->assertOk()
        ->assertJsonPath('data.employees.0.absences', ['unexcused' => 2, 'excused' => 1, 'pending' => 1])
        ->assertJsonPath('data.employees.0.salary_discount', '200.00')
        ->assertJsonPath('data.employees.0.diary_excused', '150.00')
        ->assertJsonPath('data.employees.0.diary_total', '300.00');
});

it('hr.attendance deixa lançar a presença do dia sem abrir salários nem pagamentos', function () {
    workedDay($this, '2026-12-02', '8', submit: false);
    Concerns::role($this->A, 'demo-encarregado', ['tenant.view', 'projects.view', 'hr.attendance']);
    $foreman = new Browser($this);
    $foreman->login(Scenario::member($this->A, 'demo-encarregado')->email)->assertOk();

    $day = $foreman->get('/api/v1/hr/attendance?date=2026-12-02')->assertOk()->json('data.0');
    expect($day)->not->toHaveKey('daily_rate');
    $foreman->put('/api/v1/hr/attendance', ['employee_uuid' => $this->employee, 'date' => '2026-12-03', 'note' => 'DEMO ok'])->assertOk();
    $foreman->get('/api/v1/hr/timesheet?from=2026-12-01&to=2026-12-31')->assertForbidden();
    $foreman->get('/api/v1/hr/payments')->assertForbidden();
});
