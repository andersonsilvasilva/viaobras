<?php

namespace App\Modules\Access\Services;

use App\Models\Role;
use App\Models\Tenant;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Tenancy\TenantContext;

/** Cria os papéis de uma organização NOVA: os de sistema (admin, member, viewer) e os de função prontos, com auditoria. */
final class SystemRoles
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function create(Tenant $tenant): void
    {
        $this->context->run($tenant, function () use ($tenant): void {
            foreach (PermissionCatalog::systemRoles() as $roleName => $permissions) {
                /** @var Role $role */
                $role = Role::create(['name' => $roleName, 'guard_name' => 'web', 'tenant_id' => $tenant->getKey()]);
                $role->forceFill(['is_system' => true])->save();
                $role->syncPermissions($permissions);

                $this->audit->record(AuditEvent::ROLE_CREATED, tenantId: $tenant->getKey(), userId: null,
                    entityType: 'role', entityId: $role->getKey(), new: ['name' => $roleName, 'is_system' => true, 'permissions' => $permissions]);
                $this->audit->record(AuditEvent::PERMISSION_GRANTED, tenantId: $tenant->getKey(), userId: null,
                    entityType: 'role', entityId: $role->getKey(), new: ['role' => $roleName, 'permissions' => $permissions]);
            }

            // papéis de função prontos (editáveis): ponto de partida do administrador
            foreach (PermissionCatalog::starterRoles() as $roleName => $permissions) {
                /** @var Role $role */
                $role = Role::create(['name' => $roleName, 'guard_name' => 'web', 'tenant_id' => $tenant->getKey()]);
                $role->syncPermissions($permissions);

                $this->audit->record(AuditEvent::ROLE_CREATED, tenantId: $tenant->getKey(), userId: null,
                    entityType: 'role', entityId: $role->getKey(), new: ['name' => $roleName, 'is_system' => false, 'permissions' => $permissions]);
                $this->audit->record(AuditEvent::PERMISSION_GRANTED, tenantId: $tenant->getKey(), userId: null,
                    entityType: 'role', entityId: $role->getKey(), new: ['role' => $roleName, 'permissions' => $permissions]);
            }
        });
    }
}
