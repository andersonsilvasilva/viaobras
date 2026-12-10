<?php

namespace App\Modules\Diary\Services;

use App\Models\ConstructionDiary;
use App\Models\ConstructionDiaryHistory;
use App\Models\DiaryActivity;
use App\Models\Project;
use App\Models\Schedule;
use App\Models\ScheduleProgress;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Planning\Services\Scheduler;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida do RDO (FASE6C_MODELO.md §2): rascunho → enviado → aprovado; quem aprova também devolve. Cada passo:
 * histórico + auditoria na mesma transação, com o RDO travado. Aprovar soma o executado no dia ao avanço do cronograma
 * (D-P75/D-P142), com o planejamento travado para não somar duas vezes. Aprovado não volta (D-P143).
 * Quem pode executar cada ação é decidido por quem chama.
 */
final class ConstructionDiaryWorkflow
{
    /** ação => [situação de origem, destino] */
    private const STEPS = [
        'submit' => ['draft', 'submitted'],
        'send_back' => ['submitted', 'draft'],
        'approve' => ['submitted', 'approved'],
    ];

    public const ACTIONS = ['submit', 'send_back', 'approve'];

    private const LABELS = ['submit' => 'enviar', 'send_back' => 'devolver', 'approve' => 'aprovar'];

    private const STATUS_LABELS = ['draft' => 'em rascunho', 'submitted' => 'enviado', 'approved' => 'aprovado'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly RegistryService $registry,
        private readonly Scheduler $scheduler,
        private readonly DiaryAbsences $absences,
    ) {}

    /** @return list<string> ações que a situação permite */
    public static function actionsFrom(string $status): array
    {
        return array_keys(array_filter(self::STEPS, fn (array $step) => $step[0] === $status));
    }

    /** @return array{diary: ConstructionDiary, progress: list<array<string, mixed>>} `progress` só na aprovação */
    public function run(ConstructionDiary $diary, string $action, User $actor, ?string $reason = null): array
    {
        [$from, $to] = self::STEPS[$action];
        $reason = trim((string) $reason) ?: null;

        return DB::transaction(function () use ($diary, $action, $from, $to, $actor, $reason) {
            $diary = ConstructionDiary::query()->whereKey($diary->id)->lockForUpdate()->firstOrFail();
            $old = $diary->status;

            if ($old !== $from) {
                throw ApiException::unprocessable('invalid_transition', 'Não é possível '.self::LABELS[$action].' um RDO '.self::STATUS_LABELS[$old].'.');
            }
            if ($reason === null && $action === 'send_back') {
                throw ApiException::unprocessable('reason_required', 'Informe o motivo.');
            }
            if ($action !== 'send_back') {
                ConstructionDiaryService::assertProjectOpen(Project::query()->findOrFail($diary->project_id));
            }

            $changes = ['status' => $to];
            $progress = [];
            if ($action === 'submit') {
                $changes['submitted_at'] = now();
                $this->absences->freeze($diary);
            }
            if ($action === 'approve') {
                $progress = $this->applyProgress($diary, $actor);
                $changes += ['approved_by' => $actor->getKey(), 'approved_at' => now()];
            }
            $diary->forceFill($changes)->save();

            $history = new ConstructionDiaryHistory;
            $history->forceFill(['diary_id' => $diary->id, 'action' => $action, 'from_status' => $old, 'to_status' => $to,
                'changed_by' => $actor->getKey(), 'reason' => $reason])->save();

            $this->audit->record(AuditEvent::DIARY_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'construction_diary', entityId: $diary->id, old: ['status' => $old], new: ['status' => $to],
                metadata: array_filter([
                    'action' => $action, 'reason' => $reason, 'progress' => $progress,
                    'approved_by_author' => $action === 'approve' && (int) $diary->author_id === (int) $actor->getKey(),
                ]));

            return ['diary' => $diary->refresh(), 'progress' => $progress];
        });
    }

    /**
     * O que a aprovação soma ao cronograma, sem gravar nada (também é a confirmação da D-P143).
     *
     * @return list<array{activity_id: int, task_id: ?int, description: string, from: ?string, to: ?string, applied: string, warning: ?string}>
     */
    public function preview(ConstructionDiary $diary): array
    {
        return $diary->activities()->where('status', 'executed')->get()->map(function (DiaryActivity $activity) use ($diary) {
            $line = ['activity_id' => $activity->id, 'task_id' => $activity->task_id, 'description' => $activity->description,
                'from' => null, 'to' => null, 'applied' => '0.00', 'warning' => null];

            $task = $activity->task_id === null ? null : ScheduleTask::query()->find($activity->task_id);
            if ($task === null) {
                return array_replace($line, ['warning' => 'A atividade foi excluída do planejamento: nada é somado.']);
            }
            if ($task->kind === 'summary') {
                throw ApiException::unprocessable('task_became_summary', "\"{$task->name}\" virou etapa: devolva o RDO e ajuste o lançamento.");
            }

            $current = bcadd((string) $task->percent_complete, '0', 2);
            $new = bcadd($current, $this->dayPercent($activity, $task), 2);
            // por quantidade, completar o previsto fecha em 100% mesmo com resto de arredondamento
            if ($activity->mode === 'quantity' && bccomp($new, '100', 2) === -1 && $this->quantityCompleted($diary, $activity, $task)) {
                $new = '100.00';
            }

            $warning = null;
            if (bccomp($new, '100', 2) === 1) {
                $new = '100.00';
                $warning = 'O lançamento passa de 100%: o avanço foi limitado a 100%.';
            }

            return array_replace($line, ['from' => $current, 'to' => $new, 'applied' => bcsub($new, $current, 2), 'warning' => $warning]);
        })->all();
    }

    private function applyProgress(ConstructionDiary $diary, User $actor): array
    {
        // trava o planejamento: duas aprovações ao mesmo tempo somam uma depois da outra
        $schedule = Schedule::query()->where('project_id', $diary->project_id)->lockForUpdate()->first();
        $date = $diary->diary_date->toDateString();
        $lines = $this->preview($diary);
        $changed = false;

        foreach ($lines as $line) {
            if ($line['task_id'] === null) {
                continue;
            }
            DiaryActivity::query()->findOrFail($line['activity_id'])->forceFill(['applied_percent' => $line['applied']])->save();
            if (bccomp($line['applied'], '0', 2) !== 1) {
                continue;
            }

            $task = ScheduleTask::query()->findOrFail($line['task_id']);
            $start = $task->actual_start?->toDateString() ?? $date;
            $changes = ['percent_complete' => $line['to'], 'actual_start' => $start];
            if (bccomp($line['to'], '100', 2) === 0 && $task->actual_end === null) {
                $changes['actual_end'] = max($date, $start);
            }
            $task->forceFill($changes);
            $this->registry->update($task, [], $actor);

            $history = new ScheduleProgress;
            $history->forceFill(['task_id' => $task->id, 'percent_complete' => $line['to'], 'source' => 'diary',
                'diary_id' => $diary->id, 'recorded_by' => $actor->getKey()])->save();
            $changed = true;
        }

        if ($changed) {
            $this->scheduler->recompute($schedule);
        }

        return $lines;
    }

    /** O executado no dia em % (2 casas, meio para cima). */
    private function dayPercent(DiaryActivity $activity, ScheduleTask $task): string
    {
        if ($activity->mode === 'percent') {
            return (string) $activity->percent;
        }
        if ($task->quantity === null || bccomp((string) $task->quantity, '0', 4) !== 1) {
            throw ApiException::unprocessable('task_without_quantity', "\"{$task->name}\" ficou sem quantidade prevista: devolva o RDO e lance por percentual.");
        }

        return bcadd(bcdiv(bcmul((string) $activity->quantity, '100', 8), (string) $task->quantity, 8), '0.005', 2);
    }

    /** A soma das quantidades aprovadas, com a deste dia, já cobre a quantidade prevista. */
    private function quantityCompleted(ConstructionDiary $diary, DiaryActivity $activity, ScheduleTask $task): bool
    {
        $approved = DiaryActivity::query()->where('task_id', $task->id)->where('mode', 'quantity')
            ->whereIn('diary_id', ConstructionDiary::query()->select('id')->where('status', 'approved')->whereKeyNot($diary->id))
            ->sum('quantity');

        return bccomp(bcadd((string) $approved, (string) $activity->quantity, 4), (string) $task->quantity, 4) >= 0;
    }
}
