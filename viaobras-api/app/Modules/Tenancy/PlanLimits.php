<?php

namespace App\Modules\Tenancy;

use App\Enums\MembershipStatus;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\UserInvitation;
use App\Modules\Shared\Exceptions\ApiException;

/**
 * Limites do plano (usuários e obras ativas). Só impedem o NOVO: o que já existe continua funcionando, mesmo acima do
 * limite. Chame sempre sob o TenantLock, senão duas requisições simultâneas passam juntas.
 */
final class PlanLimits
{
    public function activeUsers(Tenant $tenant): int
    {
        return TenantUser::query()->where('tenant_id', $tenant->getKey())->where('membership_status', MembershipStatus::Active->value)->count();
    }

    /** Convites que ainda podem ser aceitos (sem agendador, o vencido segue "pendente" no banco). */
    public function openInvitations(Tenant $tenant): int
    {
        return UserInvitation::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->pending()->where('expires_at', '>', now())->count();
    }

    public function activeProjects(Tenant $tenant): int
    {
        return Project::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->whereNull('deleted_at')->whereIn('status', Project::ACTIVE)->count();
    }

    /** Convidar ocupa vaga: conta os usuários ativos e os convites em aberto. */
    public function assertCanInvite(Tenant $tenant): void
    {
        $max = $this->fresh($tenant)->max_users;

        if ($max !== null && $this->activeUsers($tenant) + $this->openInvitations($tenant) >= $max) {
            throw $this->usersExceeded($max, 'Os usuários ativos e os convites em aberto já ocupam todas as vagas.');
        }
    }

    /** Aceitar convite ou reativar um vínculo. */
    public function assertCanActivateUser(Tenant $tenant): void
    {
        $max = $this->fresh($tenant)->max_users;

        if ($max !== null && $this->activeUsers($tenant) >= $max) {
            throw $this->usersExceeded($max, 'Todas as vagas estão ocupadas por usuários ativos.');
        }
    }

    public function assertCanOpenProject(Tenant $tenant): void
    {
        $max = $this->fresh($tenant)->max_active_projects;

        if ($max !== null && $this->activeProjects($tenant) >= $max) {
            throw ApiException::unprocessable('plan_limit_projects', "O plano da organização permite {$max} obra(s) ativa(s). Conclua ou cancele uma obra, ou fale com a ViaObras para ampliar o plano.");
        }
    }

    private function usersExceeded(int $max, string $reason): ApiException
    {
        return ApiException::unprocessable('plan_limit_users', "O plano da organização permite {$max} usuário(s). {$reason} Fale com a ViaObras para ampliar o plano.");
    }

    private function fresh(Tenant $tenant): Tenant
    {
        return Tenant::query()->findOrFail($tenant->getKey());
    }
}
