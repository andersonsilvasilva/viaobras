<?php

namespace App\Modules\Access\Services;

use App\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Catálogo GLOBAL de permissões e papéis iniciais. É DADO DE REFERÊNCIA instalado por comando idempotente
 * (`viaobras:sync-permissions`), versionado no código — não é seeder de demonstração. Nunca apaga nada.
 * Convenção: `modulo.acao`.
 */
final class PermissionCatalog
{
    /** @var array<string, string> permissão => módulo */
    public const PERMISSIONS = [
        'tenant.view' => 'tenant',
        'tenant.update' => 'tenant',
        'members.view' => 'members',
        'members.invite' => 'members',
        'members.manage' => 'members',
        'roles.view' => 'roles',
        'roles.manage' => 'roles',
        'settings.view' => 'settings',
        'settings.manage' => 'settings',
        'tokens.manage' => 'tokens',
        'audit.view' => 'audit',
        // Fase 2 — cadastros
        'units.view' => 'units',
        'units.manage' => 'units',
        'companies.view' => 'companies',
        'companies.manage' => 'companies',
        'customers.view' => 'customers',
        'customers.manage' => 'customers',
        'suppliers.view' => 'suppliers',
        'suppliers.manage' => 'suppliers',
        'documents.view' => 'documents',
        'documents.manage' => 'documents',
        // Fase 3 — equipes e obras (D-P28). Cargos e setores sob employees.*; grupos de recursos sob equipment.*
        'employees.view' => 'employees',
        'employees.manage' => 'employees',
        'equipment.view' => 'equipment',
        'equipment.manage' => 'equipment',
        'projects.view' => 'projects',
        'projects.manage' => 'projects',
        // Fase 4 — referências técnicas (globais, somente leitura; escrita só pelo comando de importação)
        'references.view' => 'references',
        // Fase 4B — orçamentos (aprovar não exige editar; D-P34)
        'budgets.view' => 'budgets',
        'budgets.manage' => 'budgets',
        'budgets.approve' => 'budgets',
        // Fase 4C — catálogo de insumos da organização (D-P37)
        'resources.view' => 'resources',
        'resources.manage' => 'resources',
        // Fase 5A — contratos (sempre de uma obra: o acesso por obra também vale — A-45/D-P56)
        'contracts.view' => 'contracts',
        'contracts.manage' => 'contracts',
        // Fase 5B — medições (aprovar é permissão própria; quem enviou não aprova — D-P56)
        'measurements.view' => 'measurements',
        'measurements.manage' => 'measurements',
        'measurements.approve' => 'measurements',
        // Fase 6A — planejamento da obra (com o acesso por obra — D-P24)
        'schedules.view' => 'schedules',
        'schedules.manage' => 'schedules',
        // Fase 7A — solicitações de materiais (com o acesso por obra — D-P112)
        'supplies.view' => 'supplies',
        'supplies.request' => 'supplies',
        'supplies.approve' => 'supplies',
        // Fase 7B — cotações e pedidos de compra (com o acesso por obra — D-P152)
        'supplies.quote' => 'supplies',
        'supplies.order' => 'supplies',
        'supplies.order_approve' => 'supplies',
        // Fase 7C — recebimento e estoque (com o acesso por obra — D-P170)
        'supplies.receive' => 'supplies',
        'stock.view' => 'stock',
        'stock.manage' => 'stock',
        'stock.adjust' => 'stock',
        // Fase 6C — RDO (com o acesso por obra — D-P24)
        'diary.view' => 'diary',
        'diary.manage' => 'diary',
        'diary.approve' => 'diary',
        // Fase 8A — Financeiro (D-F02: só o administrador por padrão; título com obra segue o acesso por obra)
        'finance.view' => 'finance',
        'finance.manage' => 'finance',
        'finance.pay' => 'finance',
        // RH (valores de diária e hora extra são dados salariais: só o administrador por padrão)
        'hr.view' => 'hr',
        'hr.manage' => 'hr',
    ];

    public const ADMIN_ROLE = 'admin';

    /**
     * Permissões de GESTÃO DE ACESSO: nunca podem ser abilities de um token (D-29). Um token vazado não pode
     * emitir outros tokens, mexer em papéis, suspender usuários ou convidar pessoas.
     */
    public const RESTRICTED_FOR_TOKENS = ['tokens.manage', 'roles.manage', 'members.manage', 'members.invite'];

    /** @return list<string> abilities que um token PODE receber (catálogo menos gestão de acesso) */
    public static function tokenAssignable(): array
    {
        return array_values(array_diff(array_keys(self::PERMISSIONS), self::RESTRICTED_FOR_TOKENS));
    }

    /**
     * Papéis de sistema criados em cada tenant no provisionamento (não podem ser excluídos nem editados).
     * Mudanças aqui valem para tenants NOVOS; papéis de tenants existentes só mudam com autorização expressa.
     */
    public static function systemRoles(): array
    {
        return [
            self::ADMIN_ROLE => array_keys(self::PERMISSIONS),
            'member' => ['tenant.view', 'members.view', 'roles.view', 'settings.view',
                'units.view', 'companies.view', 'customers.view', 'suppliers.view', 'documents.view',
                // D-P28: sem employees.view (dados pessoais); obras visíveis só com acesso por obra (D-P24)
                'equipment.view', 'projects.view',
                // Fase 4: bases técnicas públicas
                'references.view', 'budgets.view', 'resources.view',
                // Fase 5: contratos (consulta)
                'contracts.view', 'measurements.view',
                // Fase 6: planejamento (consulta)
                'schedules.view',
                // Fase 7A: suprimentos (consulta); 7C: estoque (consulta)
                'supplies.view', 'stock.view',
                // Fase 6C: RDO (consulta)
                'diary.view'],
            'viewer' => ['tenant.view'],
        ];
    }

    /** @return array{created: list<string>, existing: list<string>} */
    public function sync(): array
    {
        $created = [];
        $existing = [];

        foreach (self::PERMISSIONS as $name => $module) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['module' => $module],
            );

            if ($permission->wasRecentlyCreated) {
                $created[] = $name;

                continue;
            }

            if ($permission->module !== $module) {
                $permission->forceFill(['module' => $module])->save();
            }
            $existing[] = $name;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return ['created' => $created, 'existing' => $existing];
    }
}
