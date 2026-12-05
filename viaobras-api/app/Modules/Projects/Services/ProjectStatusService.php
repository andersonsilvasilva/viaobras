<?php

namespace App\Modules\Projects\Services;

use App\Models\Project;
use App\Models\ProjectStatusHistory;
use App\Models\User;
use App\Modules\Access\Services\TenantLock;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Tenancy\PlanLimits;
use App\Modules\Tenancy\TenantContext;

/**
 * Única forma de mudar o status de uma obra (D-P27): transição permitida (Project::TRANSITIONS),
 * histórico append-only e auditoria na MESMA transação, com a linha da obra travada (sem corrida).
 */
final class ProjectStatusService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
    ) {}

    public function change(Project $project, string $to, ?string $reason, User $actor): Project
    {
        $tenant = $this->context->tenantOrFail();

        // trava a organização antes da obra: reabrir ocupa uma vaga do plano
        return $this->lock->run($tenant, function () use ($tenant, $project, $to, $reason, $actor) {
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! Project::canTransition($from, $to)) {
                throw ApiException::unprocessable('invalid_transition', "Transição de status não permitida: {$from} → {$to}.");
            }

            if (! in_array($from, Project::ACTIVE, true) && in_array($to, Project::ACTIVE, true)) {
                $this->limits->assertCanOpenProject($tenant);
            }

            $changes = ['status' => $to];
            if ($to === 'completed') {
                // Concluir a obra fecha os marcadores: 100% e término real (hoje, sem ficar antes do início).
                $changes['progress'] = 100;
                $changes['actual_end_date'] = $locked->actual_end_date?->toDateString()
                    ?? max(now()->startOfDay(), $locked->start_date ?? now()->startOfDay())->toDateString();
            }
            if ($from === 'completed') {
                $changes['actual_end_date'] = null; // obra reaberta: o término real deixa de valer
            }
            $locked->forceFill($changes)->save();

            $history = new ProjectStatusHistory;
            $history->forceFill([
                'project_id' => $locked->id, 'from_status' => $from, 'to_status' => $to,
                'changed_by' => $actor->getKey(), 'reason' => $reason,
            ])->save();

            $this->audit->record(AuditEvent::PROJECT_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'project', entityId: $locked->id, old: ['status' => $from], new: $changes,
                metadata: $reason === null ? [] : ['reason' => $reason]);

            return $project->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
