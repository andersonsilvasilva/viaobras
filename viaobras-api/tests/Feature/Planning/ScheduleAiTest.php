<?php

use App\Models\AiSuggestion;
use App\Models\AuditLog;
use App\Models\PlatformAiSetting;
use App\Modules\Audit\AuditEvent;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;
use Tests\Support\Scenario;

/*
 * Fase 9 — planejamento com IA: chave guardada cifrada pela plataforma, recurso só a partir do plano Pro, tetos de uso,
 * resposta da IA sempre validada pelo servidor, e nada vira planejamento sem a aprovação da pessoa. Dados "DEMO".
 */

const AI_KEY = 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz-0123456789';
const AI_DESC = 'DEMO Casa térrea de 120 m² em alvenaria estrutural, com fundação em radier, cobertura cerâmica e acabamento padrão médio.';

beforeEach(function () {
    RateLimiter::clear('login');
    Cache::flush();
    Scenario::catalog();
    $this->A = Scenario::tenant();
    $this->A->forceFill(['plan' => 'pro'])->save();
    $this->admin = Scenario::member($this->A, 'admin', ['email' => 'plataforma@exemplo.test']);
    config(['viaobras.platform_admins' => ['plataforma@exemplo.test']]);
    $this->b = new Browser($this);
    $this->b->login($this->admin->email)->assertOk();
    $co = $this->b->post('/api/v1/companies', ['legal_name' => 'DEMO Construtora', 'document_number' => '11222333000181'])->json('data.uuid');
    $this->obra = $this->b->post('/api/v1/projects', ['company_uuid' => $co, 'name' => 'DEMO Obra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $this->url = "/api/v1/projects/{$this->obra}/schedule";
});

/** Resposta simulada da Anthropic: a IA "chama a ferramenta" com este planejamento. */
function iaResposta(?array $input = null, int $in = 1200, int $out = 900): array
{
    $input ??= [
        'resumo' => 'Obra em três etapas.',
        'premissas' => ['Terreno plano e sem lençol freático alto.'],
        'etapas' => [
            ['nome' => 'Fundação', 'atividades' => [
                ['id' => 'a1', 'nome' => 'Locação da obra', 'duracao_dias' => 2, 'depende_de' => []],
                ['id' => 'a2', 'nome' => 'Radier', 'duracao_dias' => 6, 'depende_de' => ['a1']],
            ]],
            ['nome' => 'Alvenaria', 'atividades' => [
                ['id' => 'a3', 'nome' => 'Elevação das paredes', 'duracao_dias' => 15, 'depende_de' => ['a2']],
                ['id' => 'a4', 'nome' => 'Vergas e cintas', 'duracao_dias' => 4, 'depende_de' => ['a3']],
            ]],
            ['nome' => 'Cobertura', 'atividades' => [
                ['id' => 'a5', 'nome' => 'Telhado', 'duracao_dias' => 8, 'depende_de' => ['a4', 'a2']],
            ]],
        ],
    ];

    return ['id' => 'msg_x', 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => $in, 'output_tokens' => $out],
        'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'propor_planejamento', 'input' => $input]]];
}

function iaFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::fake($stubs);
}

/** Plataforma com a chave da IA cadastrada (a Anthropic "aceita" a chave). */
function iaConfigurar(object $t): void
{
    iaFake(['api.anthropic.com/v1/models*' => Http::response(['data' => []])]);
    $t->b->put('/api/v1/platform/ai', ['api_key' => AI_KEY])->assertOk();
}

function iaPropor(object $t, ?array $resposta = null, array $body = []): TestResponse
{
    iaFake(['api.anthropic.com/v1/messages' => Http::response($resposta ?? iaResposta())]);

    return $t->b->post("{$t->url}/ai/proposals", $body + ['description' => AI_DESC]);
}

it('plataforma: a chave é validada, guardada cifrada, mascarada e nunca sai da API nem da auditoria', function () {
    $this->b->get('/api/v1/platform/ai')->assertOk()->assertJsonPath('data.configured', false);

    iaFake(['api.anthropic.com/v1/models*' => Http::response(['error' => 'invalid x-api-key'], 401)]);
    $this->b->put('/api/v1/platform/ai', ['api_key' => AI_KEY])->assertUnprocessable()->assertJsonPath('error.code', 'ai_key_rejected');
    expect(PlatformAiSetting::query()->count())->toBe(0);

    iaConfigurar($this);
    $res = $this->b->get('/api/v1/platform/ai')->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.key_hint', '••••6789');
    expect($res->getContent())->not->toContain(AI_KEY)
        ->and(DB::table('platform_ai_settings')->value('api_key'))->not->toContain('sk-ant')
        ->and(PlatformAiSetting::query()->first()->api_key)->toBe(AI_KEY);

    $this->b->put('/api/v1/platform/ai', ['model' => 'claude-opus-5-5'])->assertOk()->assertJsonPath('data.model', 'claude-opus-5-5');
    $this->b->delete('/api/v1/platform/ai')->assertOk()->assertJsonPath('data.configured', false);
    $this->b->delete('/api/v1/platform/ai')->assertNotFound();

    $logs = AuditLog::query()->whereIn('event', [AuditEvent::AI_PROVIDER_CONFIGURED, AuditEvent::AI_PROVIDER_REMOVED])->get();
    expect($logs)->toHaveCount(3)->and(json_encode($logs->toArray()))->not->toContain(AI_KEY);

    // quem não é administrador da plataforma não alcança a tela
    $this->b->post('/api/v1/auth/logout');
    $membro = Scenario::member($this->A, 'member', ['email' => 'membro@exemplo.test']);
    $this->b->login($membro->email)->assertOk();
    $this->b->get('/api/v1/platform/ai')->assertForbidden();
});

it('disponibilidade: Start não tem o recurso; Pro precisa da chave da plataforma; organização sem plano definido não é limitada', function () {
    $this->b->get("{$this->url}/ai")->assertOk()->assertJsonPath('data.reason', 'not_configured');
    iaConfigurar($this);
    $this->b->get("{$this->url}/ai")->assertOk()->assertJsonPath('data.available', true);

    $this->A->forceFill(['plan' => 'start'])->save();
    $this->b->get("{$this->url}/ai")->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'plan');
    iaPropor($this)->assertForbidden()->assertJsonPath('error.code', 'ai_plan_required');

    $this->A->forceFill(['plan' => null])->save();
    $this->b->get("{$this->url}/ai")->assertOk()->assertJsonPath('data.available', true);
});

it('propõe: valida e numera a resposta, registra uso e auditoria, e envia só o texto digitado', function () {
    iaConfigurar($this);
    $res = iaPropor($this)->assertCreated()->assertJsonPath('data.status', 'proposed')->assertJsonPath('data.start_date', '2026-03-02');
    $stages = $res->json('data.stages');

    expect(collect($stages)->pluck('key')->all())->toBe(['1', '2', '3'])
        ->and($stages[0]['activities'][1])->toMatchArray(['key' => '1.2', 'name' => 'Radier', 'duration_days' => 6, 'predecessors' => ['1.1']])
        ->and($stages[2]['activities'][0]['predecessors'])->toBe(['2.2', '1.2']);

    $log = DB::table('ai_usage_logs')->first();
    expect($log->status)->toBe('ok')->and($log->input_tokens)->toBe(1200)->and($log->output_tokens)->toBe(900)->and($log->feature)->toBe('schedule_plan');
    expect(AuditLog::query()->where('event', AuditEvent::AI_SCHEDULE_PROPOSED)->count())->toBe(1);

    Http::assertSent(function (Request $r) {
        return str_contains($r->url(), '/v1/messages') && $r->hasHeader('x-api-key', AI_KEY)
            && str_contains($r['messages'][0]['content'], AI_DESC) && ! str_contains(json_encode($r->data()), 'DEMO Construtora') && ! str_contains(json_encode($r->data()), AI_KEY);
    });
});

it('não confia na resposta da IA: dependência só para trás, texto limpo, duração e quantidade limitadas', function () {
    iaConfigurar($this);
    $res = iaPropor($this, iaResposta([
        'resumo' => '<b>Plano</b>', 'premissas' => ['ok', ''],
        'etapas' => [
            ['nome' => '   ', 'atividades' => [['id' => 'x', 'nome' => 'Sem etapa nomeada', 'duracao_dias' => 3, 'depende_de' => []]]],
            ['nome' => 'Etapa <script>alert(1)</script>', 'atividades' => [
                ['id' => 'p', 'nome' => 'Primeira', 'duracao_dias' => 9999, 'depende_de' => ['q', 'x', 'p', 'nao-existe']], // q vem depois; x foi descartada
                ['id' => 'q', 'nome' => "Segunda\nlinha", 'duracao_dias' => 0, 'depende_de' => ['p']],
                ['id' => 'r', 'nome' => '', 'duracao_dias' => 2, 'depende_de' => []],
            ]],
            ['nome' => 'Vazia', 'atividades' => []],
        ],
    ]))->assertCreated();

    expect($res->json('data.summary'))->toBe('Plano')
        ->and($res->json('data.stages'))->toHaveCount(1)
        ->and($res->json('data.stages.0.name'))->toBe('Etapa alert(1)')
        ->and($res->json('data.stages.0.key'))->toBe('1')
        ->and($res->json('data.stages.0.activities'))->toHaveCount(2)
        ->and($res->json('data.stages.0.activities.0'))->toMatchArray(['key' => '1.1', 'duration_days' => 365, 'predecessors' => []])
        ->and($res->json('data.stages.0.activities.1'))->toMatchArray(['name' => 'Segunda linha', 'duration_days' => 1, 'predecessors' => ['1.1']]);
});

it('resposta inutilizável, incompleta ou erro da Anthropic: nada é criado e a tentativa conta no uso', function () {
    iaConfigurar($this);
    iaPropor($this, iaResposta(['resumo' => 'x', 'premissas' => [], 'etapas' => []]))->assertUnprocessable()->assertJsonPath('error.code', 'ai_invalid_response');
    iaPropor($this, ['stop_reason' => 'max_tokens', 'content' => [], 'usage' => []])->assertUnprocessable()->assertJsonPath('error.code', 'ai_invalid_response');

    iaFake(['api.anthropic.com/v1/messages' => Http::response(['error' => 'overloaded'], 529)]);
    $this->b->post("{$this->url}/ai/proposals", ['description' => AI_DESC])->assertUnprocessable()->assertJsonPath('error.code', 'ai_unavailable');

    expect(AiSuggestion::query()->count())->toBe(0)->and(DB::table('ai_usage_logs')->where('status', 'error')->count())->toBe(2); // incompleta e erro da Anthropic
});

it('valida o pedido: texto curto, prazo absurdo e obra que já tem planejamento', function () {
    iaConfigurar($this);
    iaPropor($this, null, ['description' => 'curto'])->assertUnprocessable();
    iaPropor($this, null, ['target_days' => 2])->assertUnprocessable();

    $this->b->post($this->url, ['origin' => 'blank'])->assertCreated();
    $this->b->post("{$this->url}/tasks", ['name' => 'DEMO Atividade'])->assertCreated();
    iaPropor($this)->assertUnprocessable();
    expect(DB::table('ai_usage_logs')->count())->toBe(0);
});

it('aprovação: cria o planejamento só com o que a pessoa manteve, com dependências e datas calculadas', function () {
    iaConfigurar($this);
    $sug = iaPropor($this)->assertCreated()->json('data.uuid');
    expect(DB::table('schedules')->count())->toBe(0); // proposta não é planejamento

    // desmarca "Vergas e cintas" (2.2): o Telhado passa a depender só do Radier
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['exclude' => ['2.2']])->assertCreated();

    $data = $this->b->get($this->url)->assertOk()->json('data');
    $tasks = collect($data['tasks']);
    expect($data['schedule']['origin'])->toBe('ai')
        ->and($tasks->where('kind', 'task')->pluck('name')->all())->toBe(['Locação da obra', 'Radier', 'Elevação das paredes', 'Telhado'])
        ->and($tasks->where('kind', 'summary')->pluck('name')->all())->toBe(['Fundação', 'Alvenaria', 'Cobertura']);

    $byName = $tasks->keyBy('name');
    // 02/03: Locação 2 dias → 02–03; Radier 6 → 04–09; o Telhado depende só do Radier (Vergas foi recusada)
    expect($byName['Locação da obra'])->toMatchArray(['start' => '2026-03-02', 'end' => '2026-03-03'])
        ->and($byName['Radier'])->toMatchArray(['start' => '2026-03-04', 'end' => '2026-03-09'])
        ->and($byName['Telhado']['predecessors'])->toHaveCount(1);

    expect(AiSuggestion::query()->first())->status->toBe('applied')->reviewed_by->not->toBeNull();
    $log = AuditLog::query()->where('event', AuditEvent::AI_SCHEDULE_APPLIED)->first();
    expect($log->metadata)->toMatchArray(['activities' => 4, 'excluded' => 1]);

    // proposta usada não pode ser aplicada de novo
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply")->assertStatus(409);
});

it('aprovação: chave inexistente na seleção, nada mantido e etapa inteira recusada', function () {
    iaConfigurar($this);
    $sug = iaPropor($this)->assertCreated()->json('data.uuid');

    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['exclude' => ['9.9']])->assertUnprocessable();
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['exclude' => ['1', '2', '3']])->assertUnprocessable();
    expect(DB::table('schedules')->count())->toBe(0);

    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['exclude' => ['2']])->assertCreated(); // etapa Alvenaria inteira
    $names = collect($this->b->get($this->url)->json('data.tasks'))->pluck('name')->all();
    expect($names)->not->toContain('Alvenaria')->and($names)->toContain('Telhado');
    // dependência do Telhado em "Vergas" some junto; restou só a do Radier
    expect(collect($this->b->get($this->url)->json('data.tasks'))->firstWhere('name', 'Telhado')['predecessors'])->toHaveCount(1);
});

it('descartar: a proposta fecha e não pode mais ser aplicada', function () {
    iaConfigurar($this);
    $sug = iaPropor($this)->assertCreated()->json('data.uuid');
    $this->b->delete("{$this->url}/ai/proposals/{$sug}")->assertOk();
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply")->assertStatus(409);
    expect(AuditLog::query()->where('event', AuditEvent::AI_SCHEDULE_DISCARDED)->count())->toBe(1)->and(DB::table('schedules')->count())->toBe(0);
});

it('tetos de uso: por usuário por hora, e a hora seguinte libera', function () {
    config(['viaobras.ai.per_user_per_hour' => 2]);
    iaConfigurar($this);
    iaPropor($this)->assertCreated();
    iaPropor($this)->assertCreated();
    iaPropor($this)->assertStatus(429)->assertJsonPath('error.code', 'ai_limit_reached');

    DB::table('ai_usage_logs')->update(['created_at' => now()->subMinutes(90)]); // a sessão expira com travelTo: recua o registro
    iaPropor($this)->assertCreated();
});

it('tetos de uso: da organização por dia', function () {
    config(['viaobras.ai.per_organization_per_day' => 1, 'viaobras.ai.per_user_per_hour' => 50]);
    iaConfigurar($this);
    iaPropor($this)->assertCreated();
    iaPropor($this)->assertStatus(429);
});

it('acesso: quem só consulta não gera nem aprova, e outra organização não alcança a obra nem a proposta', function () {
    iaConfigurar($this);
    $sug = iaPropor($this)->assertCreated()->json('data.uuid');

    $this->b->post('/api/v1/auth/logout');
    $leitor = Scenario::member($this->A, 'member', ['email' => 'leitor@exemplo.test']);
    $this->b->login($leitor->email)->assertOk();
    $this->b->post("{$this->url}/ai/proposals", ['description' => AI_DESC])->assertForbidden();
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply")->assertForbidden();
    $this->b->delete("{$this->url}/ai/proposals/{$sug}")->assertForbidden();

    $this->b->post('/api/v1/auth/logout');
    $B = Scenario::tenant();
    $B->forceFill(['plan' => 'pro'])->save();
    $outro = Scenario::member($B, 'admin', ['email' => 'outro@exemplo.test']);
    $this->b->login($outro->email)->assertOk();
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply")->assertNotFound();
    $this->b->post("{$this->url}/ai/proposals", ['description' => AI_DESC])->assertNotFound();
});

it('fases da obra: com o pedido, as etapas aprovadas viram fases; sem fases novas se a obra já tem', function () {
    iaConfigurar($this);
    $fases = fn () => collect($this->b->get("/api/v1/projects/{$this->obra}")->assertOk()->json('data.phases'))->pluck('name')->all();

    $sug = iaPropor($this)->assertCreated()->json('data.uuid');
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['create_phases' => true, 'exclude' => ['2']])->assertCreated(); // sem a etapa Alvenaria
    expect($fases())->toBe(['Fundação', 'Cobertura'])
        ->and(AuditLog::query()->where('event', AuditEvent::AI_SCHEDULE_APPLIED)->first()->metadata['phases'])->toBe(2);

    // recomeça: a obra já tem fases, nada é duplicado
    $this->b->delete($this->url)->assertNoContent();
    $sug = iaPropor($this)->assertCreated()->json('data.uuid');
    $this->b->post("{$this->url}/ai/proposals/{$sug}/apply", ['create_phases' => true])->assertCreated();
    expect($fases())->toBe(['Fundação', 'Cobertura']);

    // sem pedir: nenhuma fase
    $outra = $this->b->post('/api/v1/projects', ['company_uuid' => DB::table('companies')->value('uuid'), 'name' => 'DEMO Outra', 'start_date' => '2026-03-02'])->assertCreated()->json('data.uuid');
    $url = "/api/v1/projects/{$outra}/schedule";
    iaFake(['api.anthropic.com/v1/messages' => Http::response(iaResposta())]);
    $sug = $this->b->post("{$url}/ai/proposals", ['description' => AI_DESC])->assertCreated()->json('data.uuid');
    $this->b->post("{$url}/ai/proposals/{$sug}/apply")->assertCreated();
    expect($this->b->get("/api/v1/projects/{$outra}")->json('data.phases'))->toBeEmpty();
});
