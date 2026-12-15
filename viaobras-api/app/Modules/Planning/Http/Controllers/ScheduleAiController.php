<?php

namespace App\Modules\Planning\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AiSuggestion;
use App\Models\Project;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Planning\Ai\ScheduleAiGuard;
use App\Modules\Planning\Ai\SchedulePlanner;
use App\Modules\Planning\Http\Requests\ScheduleRequest;
use App\Modules\Planning\Services\ScheduleService;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Planejamento com IA (Fase 9): a IA propõe, a pessoa revisa e só então o planejamento é criado. Mesmo acesso do
 * restante do planejamento: `schedules.manage` e nível `edit` na obra (D-P24).
 */
class ScheduleAiController extends Controller
{
    public function __construct(
        private readonly ProjectAccess $access,
        private readonly ScheduleAiGuard $guard,
        private readonly SchedulePlanner $planner,
        private readonly ScheduleService $schedules,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /** Se o recurso está disponível para esta organização (a tela mostra o motivo quando não está). */
    public function status(Request $request, string $uuid): JsonResponse
    {
        $this->project($request, $uuid);

        return response()->json(['data' => $this->guard->availability()]);
    }

    public function propose(ScheduleRequest $request, string $uuid): JsonResponse
    {
        $project = $this->project($request, $uuid);
        $suggestion = $this->planner->propose($project, $request->user(), trim($request->validated('description')), $request->validated('target_days'));

        return response()->json(['data' => $this->present($suggestion)], 201);
    }

    /** Aprova a proposta (menos o que a pessoa desmarcou) e cria o planejamento. */
    public function apply(ScheduleRequest $request, string $uuid, string $suggestion): JsonResponse
    {
        $project = $this->project($request, $uuid);
        $row = $this->suggestion($project, $suggestion);
        $this->guard->assertAvailable();
        $exclude = array_values(array_unique($request->validated('exclude') ?? []));

        $stages = $this->withoutExcluded($row->payload['stages'], $exclude);
        if (SchedulePlanner::countActivities($stages) === 0) {
            throw new DomainRuleException('Mantenha ao menos uma atividade para criar o planejamento.');
        }

        DB::transaction(function () use ($row, $project, $request, $stages, $exclude) {
            $row = AiSuggestion::query()->lockForUpdate()->findOrFail($row->id);
            if ($row->status !== 'proposed') {
                throw ApiException::conflict('ai_suggestion_closed', 'Esta proposta já foi usada ou descartada.');
            }
            $schedule = $this->schedules->createFromProposal($project, $stages, $request->user());
            $phases = $request->boolean('create_phases') ? $this->schedules->createPhases($project, $schedule, $request->user()) : 0;
            $row->forceFill(['status' => 'applied', 'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now()])->save();
            $this->audit->record(AuditEvent::AI_SCHEDULE_APPLIED, tenantId: $this->context->idOrFail(), userId: $request->user()->getKey(), entityType: 'project', entityId: $project->id,
                metadata: ['suggestion' => $row->uuid, 'activities' => SchedulePlanner::countActivities($stages), 'excluded' => count($exclude), 'phases' => $phases]);
        });

        return response()->json(['data' => ['applied' => true]], 201);
    }

    public function discard(Request $request, string $uuid, string $suggestion): JsonResponse
    {
        $project = $this->project($request, $uuid);
        $row = $this->suggestion($project, $suggestion);
        DB::transaction(function () use ($row, $project, $request) {
            $row->forceFill(['status' => 'discarded', 'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now()])->save();
            $this->audit->record(AuditEvent::AI_SCHEDULE_DISCARDED, tenantId: $this->context->idOrFail(), userId: $request->user()->getKey(), entityType: 'project', entityId: $project->id,
                metadata: ['suggestion' => $row->uuid]);
        });

        return response()->json(['data' => ['discarded' => true]]);
    }

    /**
     * Retira as atividades (ou etapas inteiras) desmarcadas, as dependências que apontavam para elas e as etapas que
     * ficaram vazias.
     *
     * @param  list<array<string, mixed>>  $stages
     * @param  list<string>  $exclude  chaves da proposta ("2" = etapa, "2.3" = atividade)
     * @return list<array<string, mixed>>
     */
    private function withoutExcluded(array $stages, array $exclude): array
    {
        $known = [];
        foreach ($stages as $s) {
            $known[$s['key']] = true;
            foreach ($s['activities'] as $a) {
                $known[$a['key']] = true;
            }
        }
        if (array_diff($exclude, array_keys($known)) !== []) {
            throw new DomainRuleException('A seleção não corresponde a esta proposta.');
        }

        $kept = [];
        foreach ($stages as $s) {
            if (in_array($s['key'], $exclude, true)) {
                continue;
            }
            $s['activities'] = array_values(array_filter($s['activities'], fn ($a) => ! in_array($a['key'], $exclude, true)));
            if ($s['activities'] !== []) {
                $kept[] = $s;
            }
        }
        $alive = [];
        foreach ($kept as $s) {
            foreach ($s['activities'] as $a) {
                $alive[$a['key']] = true;
            }
        }
        foreach ($kept as &$s) {
            foreach ($s['activities'] as &$a) {
                $a['predecessors'] = array_values(array_filter($a['predecessors'], fn ($p) => isset($alive[$p])));
            }
            unset($a);
        }
        unset($s);

        return $kept;
    }

    /** @return array<string, mixed> */
    private function present(AiSuggestion $s): array
    {
        return ['uuid' => $s->uuid, 'status' => $s->status, 'summary' => $s->payload['summary'], 'assumptions' => $s->payload['assumptions'],
            'start_date' => $s->payload['start_date'], 'stages' => $s->payload['stages']];
    }

    private function suggestion(Project $project, string $uuid): AiSuggestion
    {
        $row = AiSuggestion::query()->where('uuid', $uuid)->where('project_id', $project->id)->where('organization_id', $this->context->idOrFail())
            ->where('feature', ScheduleAiGuard::FEATURE)->first() ?? throw ApiException::notFound();
        if ($row->status !== 'proposed') {
            throw ApiException::conflict('ai_suggestion_closed', 'Esta proposta já foi usada ou descartada.');
        }

        return $row;
    }

    private function project(Request $request, string $uuid): Project
    {
        $project = Project::query()->where('uuid', $uuid)->firstOrFail();
        $level = $this->access->level($request->user(), $project);
        if ($level === null) {
            throw ApiException::notFound();
        }
        if (ProjectAccess::RANK[$level] < ProjectAccess::RANK['edit']) {
            throw ApiException::forbidden('forbidden', 'Seu acesso não permite alterar o planejamento desta obra.');
        }

        return $project;
    }
}
