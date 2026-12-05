<?php

namespace App\Modules\Platform\Services;

use App\Enums\InvitationStatus;
use App\Enums\TenantStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserInvitation;
use App\Modules\Access\Services\InvitationService;
use App\Modules\Access\Services\PermissionCatalog;
use App\Modules\Access\Services\SystemRoles;
use App\Modules\Access\Services\TenantLock;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Tenancy\PlanLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Entrada de cliente novo pela PLATAFORMA (ONBOARDING_MODELO.md): cria a organização com o plano, convida o primeiro
 * administrador e altera o plano. Nunca lê dados de negócio; e só convida enquanto a organização não tem nenhum
 * usuário, para a plataforma não conseguir entrar numa organização que já é de um cliente.
 */
final class OrganizationService
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly SystemRoles $roles,
        private readonly InvitationService $invitations,
        private readonly PlanLimits $limits,
        private readonly TenantLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{plan: ?string, max_users: ?int, max_active_projects: ?int}  $plan
     * @return array{0: Tenant, 1: bool} organização e se o e-mail foi enviado
     */
    public function create(User $actor, string $name, string $adminEmail, array $plan): array
    {
        $name = trim($name);
        $columns = $this->planColumns($plan);

        $tenant = DB::transaction(function () use ($actor, $name, $columns): Tenant {
            if (Tenant::query()->withTrashed()->whereRaw('LOWER(name) = ?', [Str::lower($name)])->exists()) {
                throw ApiException::conflict('organization_exists', 'Já existe uma organização com este nome.');
            }
            $this->catalog->sync();

            $tenant = new Tenant;
            $tenant->forceFill(['name' => $name, 'slug' => $this->slug($name), 'status' => TenantStatus::Active, ...$columns])->save();

            $this->audit->record(AuditEvent::TENANT_PROVISIONED, tenantId: $tenant->getKey(), userId: $actor->getKey(),
                entityType: 'tenant', entityId: $tenant->getKey(), new: ['name' => $name, 'slug' => $tenant->slug, ...$columns],
                metadata: ['source' => 'platform']);
            $this->roles->create($tenant);

            return $tenant;
        });

        return [$tenant, $this->inviteAdmin($actor, $tenant, $adminEmail)];
    }

    /** Envia (ou reenvia, para o mesmo ou outro e-mail) o convite do primeiro administrador. */
    public function inviteAdmin(User $actor, Tenant $tenant, string $email): bool
    {
        if ($tenant->memberships()->exists()) {
            throw ApiException::conflict('organization_has_members', 'Esta organização já tem usuários. Novos convites são feitos pelo administrador dela.');
        }
        if (! $tenant->allowsAccess()) {
            throw ApiException::conflict('tenant_suspended', 'Esta organização está suspensa ou cancelada.');
        }

        $this->lock->run($tenant, function () use ($actor, $tenant): void {
            $pending = UserInvitation::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->pending()->get();

            foreach ($pending as $invitation) {
                UserInvitation::query()->withoutGlobalScopes()->whereKey($invitation->getKey())
                    ->update(['status' => InvitationStatus::Revoked->value, 'revoked_at' => now(), 'updated_at' => now()]);
                $this->audit->record(AuditEvent::INVITATION_REVOKED, tenantId: $tenant->getKey(), userId: $actor->getKey(),
                    entityType: 'invitation', entityId: $invitation->getKey(),
                    old: ['status' => 'pending'], new: ['status' => 'revoked'], metadata: ['email' => $invitation->email, 'source' => 'platform']);
            }
        });

        $role = Role::query()->forTenant($tenant->getKey())->where('name', PermissionCatalog::ADMIN_ROLE)->firstOrFail();

        return $this->invitations->createFromPlatform($actor, $tenant, $email, $role)[1];
    }

    /** @param  array{plan: ?string, max_users: ?int, max_active_projects: ?int}  $plan */
    public function changePlan(User $actor, Tenant $tenant, array $plan): void
    {
        $columns = $this->planColumns($plan);

        $this->lock->run($tenant, function () use ($actor, $tenant, $columns): void {
            $current = Tenant::query()->findOrFail($tenant->getKey());
            $old = $current->only(array_keys($columns));
            $current->forceFill($columns)->save();

            $this->audit->record(AuditEvent::TENANT_UPDATED, tenantId: $current->getKey(), userId: $actor->getKey(),
                entityType: 'tenant', entityId: $current->getKey(), old: $old, new: $columns, metadata: ['source' => 'platform']);
        });
    }

    /** @return array<string, mixed> só dados do contrato com a plataforma: nada de obras, valores ou pessoas */
    public function summary(Tenant $tenant): array
    {
        $hasMembers = $tenant->memberships()->exists();
        $invitation = $hasMembers ? null : UserInvitation::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenant->getKey())->pending()->latest('id')->first();

        return [
            'uuid' => $tenant->uuid, 'name' => $tenant->name, 'status' => $tenant->status->value,
            'plan' => $tenant->plan, 'max_users' => $tenant->max_users, 'max_active_projects' => $tenant->max_active_projects,
            'active_users' => $this->limits->activeUsers($tenant),
            'active_projects' => $this->limits->activeProjects($tenant),
            'awaiting_admin' => ! $hasMembers,
            'admin_invitation' => $invitation === null ? null : [
                'email' => $invitation->email, 'expires_at' => $invitation->expires_at->toIso8601String(), 'expired' => $invitation->isExpired(),
            ],
            'created_at' => $tenant->created_at->toIso8601String(),
        ];
    }

    /**
     * Planos da tabela trazem os limites da tabela; "enterprise" usa os informados; sem plano = sem limite.
     *
     * @param  array{plan: ?string, max_users: ?int, max_active_projects: ?int}  $plan
     * @return array{plan: ?string, max_users: ?int, max_active_projects: ?int}
     */
    private function planColumns(array $plan): array
    {
        $key = $plan['plan'];

        if ($key === null) {
            return ['plan' => null, 'max_users' => null, 'max_active_projects' => null];
        }

        $table = config("viaobras.plans.{$key}");

        return [
            'plan' => $key,
            'max_users' => $table['max_users'] ?? $plan['max_users'],
            'max_active_projects' => $table['max_active_projects'] ?? $plan['max_active_projects'],
        ];
    }

    private function slug(string $name): string
    {
        $base = rtrim(substr(Str::slug($name), 0, 70), '-');
        $base = strlen($base) < 3 ? 'org-'.Str::lower(Str::random(6)) : $base;
        $slug = $base;

        for ($n = 2; Tenant::query()->withTrashed()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
