<?php

use App\Models\AuditLog;
use App\Models\ConstructionDiary;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\JobTitle;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\PurchaseRequest;
use App\Models\ScheduleProgress;
use App\Models\ScheduleTask;
use App\Modules\Audit\AuditEvent;
use App\Modules\Diary\Services\ConstructionDiaryService;
use App\Modules\Diary\Services\ConstructionDiaryWorkflow;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Supplies\Services\PurchaseRequestService;
use App\Modules\Supplies\Services\PurchaseRequestWorkflow;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Fase 6C, etapa 1 — RDO: dados, numeração, fluxo e avanço do cronograma (FASE6C_MODELO.md, D-P139…D-P147).
 * Obra e planejamento são criados pela API já existente; as regras novas são exercitadas pelos serviços.
 * A API do RDO (permissões, acesso à obra e fotos) é a etapa 2. Dados "DEMO".
 */

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00'); // quinta-feira
    RateLimiter::clear('login');
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->admin = Scenario::member($this->A, 'admin');
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $this->co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $this->co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
});

/** Executa no tenant A, como o middleware faria numa requisição. */
function diaryTenant(object $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->A, $fn);
}

function diaryProject(object $t): Project
{
    return diaryTenant($t, fn () => Project::query()->where('uuid', $t->obra)->sole());
}

function diaryCreate(object $t, string $date = '2026-12-03', array $data = []): ConstructionDiary
{
    return diaryTenant($t, fn () => app(ConstructionDiaryService::class)->create(diaryProject($t), $date, $data, $t->admin));
}

function diaryUpdate(object $t, ConstructionDiary $diary, array $data): ConstructionDiary
{
    return diaryTenant($t, fn () => app(ConstructionDiaryService::class)->update($diary, $data, $t->admin));
}

/** @return array{diary: ConstructionDiary, progress: list<array<string, mixed>>} */
function diaryStep(object $t, ConstructionDiary $diary, string $action, ?string $reason = null): array
{
    return diaryTenant($t, fn () => app(ConstructionDiaryWorkflow::class)->run($diary, $action, $t->admin, $reason));
}

function diaryApprove(object $t, ConstructionDiary $diary): array
{
    diaryStep($t, $diary, 'submit');

    return diaryStep($t, $diary, 'approve');
}

/** @return int id de uma atividade do planejamento da obra */
function diaryTask(object $t, ?string $quantity = null, string $name = 'DEMO Contrapiso'): int
{
    $url = "/api/v1/projects/{$t->obra}/schedule";
    if (diaryTenant($t, fn () => DB::table('schedules')->doesntExist())) {
        $t->b->post($url, ['origin' => 'blank'])->assertCreated();
    }
    $data = ['name' => $name, 'planned_start' => '2026-11-30', 'duration_days' => 10]
        + ($quantity === null ? [] : ['quantity' => $quantity, 'unit_code' => 'M2']);
    $tasks = $t->b->post("{$url}/tasks", $data)->assertCreated()->json('data.tasks');

    return collect($tasks)->firstWhere('name', $name)['id'];
}

function diaryTaskRow(object $t, int $id): ScheduleTask
{
    return diaryTenant($t, fn () => ScheduleTask::query()->findOrFail($id));
}

function diaryPercent(int $task, string $percent): array
{
    return ['task_id' => $task, 'mode' => 'percent', 'percent' => $percent];
}

function diaryQuantity(int $task, string $quantity): array
{
    return ['task_id' => $task, 'mode' => 'quantity', 'quantity' => $quantity];
}

/** Funcionário da empresa da obra, na equipe entre as datas informadas (ou fora dela, sem início). */
function diaryEmployee(object $t, string $name, ?string $from = '2026-03-02', ?string $to = null): int
{
    $project = diaryProject($t);

    return diaryTenant($t, function () use ($project, $name, $from, $to) {
        $employee = Employee::query()->create(['company_id' => $project->company_id, 'name' => $name]);
        if ($from !== null) {
            ProjectMember::query()->create(['project_id' => $project->id, 'employee_id' => $employee->id, 'started_on' => $from, 'ended_on' => $to]);
        }

        return $employee->id;
    });
}

it('cria um por dia, numera por obra e não reaproveita o número do rascunho excluído', function () {
    $first = diaryCreate($this, '2026-12-02');
    $second = diaryCreate($this, '2026-12-03');

    expect(fn () => diaryCreate($this, '2026-12-03'))->toThrow(DomainRuleException::class, 'já tem um RDO');

    diaryTenant($this, fn () => app(ConstructionDiaryService::class)->delete($second, $this->admin));
    $again = diaryCreate($this, '2026-12-03');
    $retroactive = diaryCreate($this, '2026-11-20');

    expect([$first->number, $second->number, $again->number, $retroactive->number])->toBe([1, 2, 3, 4])
        ->and($first->status)->toBe('draft')
        ->and($first->author_id)->toBe($this->admin->id);
});

it('recusa data futura, data inválida e obra concluída ou cancelada', function (string $status, string $date, string $message) {
    DB::table('projects')->where('uuid', $this->obra)->update(['status' => $status]);

    expect(fn () => diaryCreate($this, $date))->toThrow(DomainRuleException::class, $message);
    expect(DB::table('construction_diaries')->count())->toBe(0);
})->with([
    'amanhã' => ['planning', '2026-12-04', 'data futura'],
    'data inexistente' => ['planning', '2026-02-30', 'Data inválida'],
    'obra concluída' => ['completed', '2026-12-03', 'concluída ou cancelada'],
    'obra cancelada' => ['canceled', '2026-12-03', 'concluída ou cancelada'],
]);

it('preenche as horas produtivas com o horário da obra e deixa vazio no dia sem trabalho', function () {
    $days = array_fill(0, 7, ['start_1' => null, 'end_1' => null, 'start_2' => null, 'end_2' => null]);
    foreach (range(1, 5) as $weekday) {
        $days[$weekday] = ['start_1' => '07:00', 'end_1' => '11:00', 'start_2' => '12:00', 'end_2' => '16:00'];
    }
    $this->b->put("/api/v1/projects/{$this->obra}/work-schedule", ['days' => $days])->assertOk();

    expect(diaryCreate($this, '2026-12-03')->productive_hours)->toEqual([['start' => '07:00', 'end' => '11:00'], ['start' => '12:00', 'end' => '16:00']])
        ->and(diaryCreate($this, '2026-11-29')->productive_hours)->toBe([]); // domingo
});

it('recusa horas produtivas sobrepostas ou com término antes do início', function (array $periods) {
    expect(fn () => diaryCreate($this, data: ['productive_hours' => $periods]))->toThrow(DomainRuleException::class, 'em ordem');
})->with([
    'sobrepostas' => [[['start' => '07:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '15:00']]],
    'invertida' => [[['start' => '12:00', 'end' => '07:00']]],
]);

it('lança só quem está na equipe na data, ou cargo com quantidade, copiando o nome', function () {
    $inside = diaryEmployee($this, 'DEMO Ana');
    $left = diaryEmployee($this, 'DEMO Saiu', '2026-03-02', '2026-11-30');
    $never = diaryEmployee($this, 'DEMO Fora', null);
    $mason = diaryTenant($this, fn () => JobTitle::query()->create(['name' => 'DEMO Pedreiro'])->id);

    foreach ([$left, $never] as $employee) {
        expect(fn () => diaryCreate($this, data: ['labor' => [['employee_id' => $employee]]]))->toThrow(DomainRuleException::class, 'não está na equipe');
    }

    $diary = diaryCreate($this, data: ['labor' => [['employee_id' => $inside, 'hours' => '8'], ['job_title_id' => $mason, 'headcount' => 3]]]);

    expect(diaryTenant($this, fn () => $diary->labor()->get()->map(fn ($l) => [$l->description, $l->headcount, $l->hours])->all()))
        ->toBe([['DEMO Ana', 1, '8.00'], ['DEMO Pedreiro', 3, null]]);
});

it('copia mão de obra e equipamentos do RDO anterior, pulando quem saiu da equipe', function () {
    $stays = diaryEmployee($this, 'DEMO Fica');
    $leaves = diaryEmployee($this, 'DEMO Sai', '2026-03-02', '2026-12-02');
    $company = diaryProject($this)->company_id;
    $mixer = diaryTenant($this, fn () => Equipment::query()->create(['company_id' => $company, 'name' => 'DEMO Betoneira'])->id);
    diaryCreate($this, '2026-12-02', [
        'labor' => [['employee_id' => $stays], ['employee_id' => $leaves]],
        'equipment' => [['equipment_id' => $mixer, 'hours_used' => '4'], ['description' => 'DEMO Andaime alugado']],
    ]);
    $diary = diaryCreate($this, '2026-12-03');

    $result = diaryTenant($this, fn () => app(ConstructionDiaryService::class)->copyFromPrevious($diary, $this->admin));

    expect($result)->toBe(['from_number' => 1, 'skipped' => ['DEMO Sai']])
        ->and(diaryTenant($this, fn () => $diary->labor()->pluck('description')->all()))->toBe(['DEMO Fica'])
        ->and(diaryTenant($this, fn () => $diary->equipment()->pluck('description')->all()))->toBe(['DEMO Betoneira', 'DEMO Andaime alugado']);
});

it('mantém o bloco anterior quando a nova lista tem erro', function () {
    $diary = diaryCreate($this, data: ['occurrences' => [['kind' => 'comment', 'description' => 'DEMO primeiro']]]);

    expect(fn () => diaryUpdate($this, $diary, ['occurrences' => [['kind' => 'comment', 'description' => 'DEMO novo'], ['kind' => 'comment', 'description' => '  ']]]))
        ->toThrow(DomainRuleException::class, 'Descreva');
    expect(diaryTenant($this, fn () => $diary->occurrences()->pluck('description')->all()))->toBe(['DEMO primeiro']);
});

it('recusa lançamento de atividade inválido', function (Closure $row, string $message) {
    $task = diaryTask($this);

    expect(fn () => diaryCreate($this, data: ['activities' => [$row($task)]]))->toThrow(DomainRuleException::class, $message);
})->with([
    'sem modo' => [fn (int $task) => ['task_id' => $task], 'por quantidade ou por percentual'],
    'mais de 100% no dia' => [fn (int $task) => diaryPercent($task, '100.01'), 'não pode passar de 100%'],
    'quantidade em atividade sem quantidade' => [fn (int $task) => diaryQuantity($task, '5'), 'lance por percentual'],
    'paralisada sem motivo' => [fn (int $task) => ['task_id' => $task, 'status' => 'paralyzed'], 'motivo da paralisação'],
    'atividade inexistente' => [fn (int $task) => diaryPercent($task + 999, '10'), 'planejamento desta obra'],
]);

it('liga material recebido só a item de solicitação aprovada, e solta a ligação quando o item é substituído', function () {
    $project = diaryProject($this);
    $requests = fn () => app(PurchaseRequestService::class);
    $request = diaryTenant($this, fn () => $requests()->create(
        ['project_id' => $project->id, 'items' => [['description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => '10']]], $this->admin));
    $item = diaryTenant($this, fn () => $request->items()->sole()->id);
    $step = fn (string $action, ?string $reason = null) => diaryTenant($this, fn () => app(PurchaseRequestWorkflow::class)
        ->run(PurchaseRequest::query()->findOrFail($request->id), $action, $this->admin, $reason));
    $row = ['movement' => 'received', 'description' => 'DEMO Areia', 'unit_code' => 'M3', 'quantity' => '4', 'purchase_request_item_id' => $item];

    expect(fn () => diaryCreate($this, data: ['materials' => [$row]]))->toThrow(DomainRuleException::class, 'aprovada ou atendida');
    $step('submit');
    $step('approve');
    $diary = diaryCreate($this, data: ['materials' => [$row]]);

    expect(diaryTenant($this, fn () => $diary->materials()->sole()->purchase_request_item_id))->toBe($item)
        ->and(diaryTenant($this, fn () => PurchaseRequest::query()->findOrFail($request->id)->status))->toBe('approved');

    $step('revoke_approval', 'DEMO rever');
    $step('send_back', 'DEMO ajustar');
    diaryTenant($this, fn () => $requests()->update(PurchaseRequest::query()->findOrFail($request->id),
        ['items' => [['description' => 'DEMO Brita', 'unit_code' => 'M3', 'quantity' => '2']]], $this->admin));

    expect(diaryTenant($this, fn () => $diary->materials()->sole()->only(['purchase_request_item_id', 'description'])))
        ->toBe(['purchase_request_item_id' => null, 'description' => 'DEMO Areia']);
});

it('só altera o rascunho, devolve com motivo e não exclui o que já foi enviado', function () {
    $diary = diaryCreate($this);
    diaryStep($this, $diary, 'submit');

    expect(fn () => diaryUpdate($this, $diary, ['notes' => 'DEMO']))->toThrow(DomainRuleException::class, 'em rascunho')
        ->and(fn () => diaryStep($this, $diary, 'send_back'))->toThrow(ApiException::class, 'motivo');

    diaryStep($this, $diary, 'send_back', 'DEMO faltou o clima');

    expect(fn () => diaryTenant($this, fn () => app(ConstructionDiaryService::class)->delete($diary, $this->admin)))
        ->toThrow(DomainRuleException::class, 'já enviado');

    $result = diaryApprove($this, $diary);

    expect($result['diary']->status)->toBe('approved')
        ->and($result['diary']->wasApprovedByAuthor())->toBeTrue()
        ->and(fn () => diaryUpdate($this, $diary, ['notes' => 'DEMO']))->toThrow(DomainRuleException::class, 'em rascunho')
        ->and(fn () => diaryStep($this, $diary, 'send_back', 'DEMO'))->toThrow(ApiException::class, 'um RDO aprovado')
        ->and(diaryTenant($this, fn () => $diary->history()->pluck('action')->all()))->toBe(['submit', 'send_back', 'submit', 'approve'])
        ->and(diaryTenant($this, fn () => AuditLog::query()->where('event', AuditEvent::DIARY_STATUS_CHANGED)->count()))->toBe(4);
});

it('soma ao cronograma o executado no dia só quando aprovado, com início e término reais', function () {
    $task = diaryTask($this);
    $monday = diaryCreate($this, '2026-11-30', ['activities' => [diaryPercent($task, '60')]]);
    $tuesday = diaryCreate($this, '2026-12-01', ['activities' => [diaryPercent($task, '70')]]);
    diaryStep($this, $monday, 'submit');

    expect(diaryTaskRow($this, $task)->percent_complete)->toBe('0.00');

    $first = diaryStep($this, $monday, 'approve');
    expect($first['progress'][0])->toMatchArray(['from' => '0.00', 'to' => '60.00', 'applied' => '60.00', 'warning' => null])
        ->and(diaryTaskRow($this, $task)->actual_start->toDateString())->toBe('2026-11-30')
        ->and(diaryTaskRow($this, $task)->actual_end)->toBeNull();

    $second = diaryApprove($this, $tuesday);
    $row = diaryTaskRow($this, $task);

    expect($second['progress'][0])->toMatchArray(['to' => '100.00', 'applied' => '40.00'])
        ->and($second['progress'][0]['warning'])->toContain('limitado a 100%')
        ->and($row->percent_complete)->toBe('100.00')
        ->and($row->actual_end->toDateString())->toBe('2026-12-01')
        ->and(diaryTenant($this, fn () => ScheduleProgress::query()->orderBy('id')->get()->map(fn ($p) => [$p->source, $p->percent_complete, $p->diary_id])->all()))
        ->toBe([['diary', '60.00', $monday->id], ['diary', '100.00', $tuesday->id]]);
});

it('converte quantidade em percentual e fecha em 100% quando a quantidade prevista é completada', function () {
    $task = diaryTask($this, '3');
    $applied = [];
    foreach (['2026-11-30', '2026-12-01', '2026-12-02'] as $date) {
        $applied[] = diaryApprove($this, diaryCreate($this, $date, ['activities' => [diaryQuantity($task, '1')]]))['progress'][0]['to'];
    }

    expect($applied)->toBe(['33.33', '66.66', '100.00']);
});

it('solta a ligação do rascunho quando a atividade sem avanço é excluída e não soma nada na aprovação', function () {
    $task = diaryTask($this);
    diaryTask($this, name: 'DEMO Outra');
    $diary = diaryCreate($this, data: ['activities' => [diaryPercent($task, '50')]]);

    $this->b->delete("/api/v1/projects/{$this->obra}/schedule/tasks/{$task}")->assertOk();
    $result = diaryApprove($this, $diary);

    expect($result['progress'][0]['warning'])->toContain('excluída')
        ->and(diaryTenant($this, fn () => $diary->activities()->sole()->only(['task_id', 'description'])))
        ->toMatchArray(['task_id' => null])
        ->and(diaryTenant($this, fn () => ScheduleProgress::query()->count()))->toBe(0);
});

it('o banco recusa dois RDOs na mesma obra e data e a exclusão do que já foi enviado', function () {
    $diary = diaryCreate($this);
    $copy = (array) DB::table('construction_diaries')->where('id', $diary->id)->first(
        ['tenant_id', 'project_id', 'diary_date', 'productive_hours', 'author_id']);
    diaryStep($this, $diary, 'submit');

    expect(fn () => DB::table('construction_diaries')->insert($copy + ['uuid' => (string) Str::uuid7(), 'number' => 9]))
        ->toThrow(QueryException::class, 'diary_date_active')
        ->and(fn () => DB::table('construction_diaries')->where('id', $diary->id)->update(['deleted_at' => now()]))
        ->toThrow(QueryException::class, 'chk_diary_deleted');
});
