<?php

namespace App\Modules\Projects\Services;

use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Concede, altera e revoga acesso a uma obra (D-P24), auditando na mesma transação.
 * O usuário-alvo já foi validado como membro ATIVO do tenant (a FK → tenant_users é a última defesa).
 */
final class ProjectAccessManager
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function grant(Project $project, int $userId, string $level, User $actor, ?string $function = null, bool $automatic = false): UserProjectAccess
    {
        return DB::transaction(function () use ($project, $userId, $level, $actor, $function, $automatic) {
            $row = UserProjectAccess::query()->where('project_id', $project->id)->where('user_id', $userId)->lockForUpdate()->first();
            $old = $row?->access_level;
            $oldFunction = $row?->project_function;
            if ($row !== null && $old === $level && $oldFunction === $function && $row->is_automatic === $automatic) {
                return $row;
            }

            $row ??= new UserProjectAccess(['project_id' => $project->id, 'user_id' => $userId]);
            $row->fill(['access_level' => $level, 'project_function' => $function, 'is_automatic' => $automatic, 'granted_by' => $actor->getKey()])->save();

            $this->record(AuditEvent::PROJECT_ACCESS_GRANTED, $project, $actor,
                $old === null ? null : ['user_id' => $userId, 'access_level' => $old, 'function' => $oldFunction],
                ['user_id' => $userId, 'access_level' => $level, 'function' => $function, 'automatic' => $automatic]);

            return $row;
        });
    }

    /**
     * Acesso automático do responsável técnico (função engenheiro) e do encarregado (função encarregado) da obra,
     * quando o funcionário está ligado a um usuário ativo da organização: nível "editar". Quem já tem acesso
     * concedido à mão não é alterado; o acesso automático de quem deixou de ser responsável é retirado.
     */
    public function syncResponsibles(Project $project, User $actor): void
    {
        DB::transaction(function () use ($project, $actor) {
            $wanted = [];
            foreach ([[$project->technical_manager_id, 'engineer'], [$project->foreman_id, 'foreman']] as [$employeeId, $function]) {
                $userId = $employeeId ? Employee::query()->whereKey($employeeId)->value('user_id') : null;
                if ($userId !== null && DB::table('tenant_users')->where('tenant_id', $project->tenant_id)->where('user_id', $userId)->where('membership_status', 'active')->exists()) {
                    $wanted[$userId] ??= $function;
                }
            }

            foreach ($wanted as $userId => $function) {
                if (! UserProjectAccess::query()->where('project_id', $project->id)->where('user_id', $userId)->exists()) {
                    $this->grant($project, $userId, 'edit', $actor, $function, automatic: true);
                }
            }

            UserProjectAccess::query()->where('project_id', $project->id)->where('is_automatic', true)
                ->whereNotIn('user_id', array_keys($wanted))->get()
                ->each(fn (UserProjectAccess $row) => $this->revoke($project, $row, $actor));
        });
    }

    public function revoke(Project $project, UserProjectAccess $row, User $actor): void
    {
        DB::transaction(function () use ($project, $row, $actor) {
            $row->delete();
            $this->record(AuditEvent::PROJECT_ACCESS_REVOKED, $project, $actor,
                ['user_id' => $row->user_id, 'access_level' => $row->access_level], null);
        });
    }

    private function record(string $event, Project $project, User $actor, ?array $old, ?array $new): void
    {
        $this->audit->record($event, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
            entityType: 'project', entityId: $project->id, old: $old, new: $new);
    }
}
