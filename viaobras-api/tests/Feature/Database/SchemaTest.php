<?php

use Illuminate\Support\Facades\DB;

const PHASE1_TABLES = [
    'audit_logs', 'failed_jobs', 'model_has_permissions', 'model_has_roles', 'password_reset_tokens',
    'permissions', 'personal_access_tokens', 'role_has_permissions', 'roles', 'tenant_domains',
    'tenant_settings', 'tenant_users', 'tenants', 'user_invitations', 'users',
];

/** Fase 2 (FASE2_MODELO.md), acrescentadas por etapa. */
const PHASE2_TABLES = [
    'companies', 'company_addresses', 'company_branch_addresses', 'company_branch_contacts', 'company_branches',
    'company_contacts', 'customer_addresses', 'customer_contacts', 'customers', 'document_categories',
    'construction_diaries', 'construction_diary_history', 'diary_absences', 'diary_activities', 'diary_equipment', 'diary_labor',
    'diary_materials', 'diary_occurrences', 'diary_visits', 'document_links', 'document_permissions', 'document_versions', 'documents', 'supplier_addresses',
    'supplier_contacts', 'suppliers', 'units_of_measure',
];

/** Fase 3 (FASE3_MODELO.md), etapas 1 a 4. */
const PHASE3_TABLES = [
    'departments', 'report_layouts', 'hr_folders', 'hr_folder_files', 'employee_certifications', 'employee_punches', 'hr_payments', 'hr_payment_items', 'hr_payment_allocations', 'employee_attendances', 'employee_documents', 'epi_items', 'absence_reasons', 'employees', 'equipment', 'job_titles', 'project_addresses',
    'project_members', 'project_phases', 'project_status_history', 'projects', 'resource_groups',
    'user_companies', 'user_project_access',
    // calendário e horários da obra (CALENDARIO_OBRA_MODELO.md)
    'project_calendar_exceptions', 'work_schedules',
];

/** Fase 4A (FASE4_MODELO.md): referências técnicas GLOBAIS (sem tenant_id, D-P29). */
const PHASE4_TABLES = [
    'reference_composition_items', 'reference_compositions', 'reference_datasets', 'reference_imports',
    'reference_resource_prices', 'reference_resources', 'reference_sources', 'reference_units',
    // 4B — orçamentos
    'budget_approvals', 'budget_bdi', 'budget_composition_items', 'budget_compositions', 'budget_groups', 'budget_indirect_costs',
    'budget_item_resources', 'budget_items', 'budget_status_history', 'budget_versions', 'budgets',
    // 4C — catálogo de insumos
    'resource_labor_costs', 'resources',
];

/** Fase 5A (FASE5_MODELO.md): contratos da obra. */
const PHASE5_TABLES = [
    'contract_addenda', 'contract_addendum_items', 'contract_items', 'contract_status_history', 'contracts', 'measurement_approvals', 'measurement_items', 'measurement_status_history', 'measurements',
    // 6A — planejamento
    'schedule_baselines', 'schedule_dependencies', 'schedule_progress_history', 'schedule_tasks', 'schedules',
    // 6B — recursos do planejamento e composições próprias
    'own_compositions', 'schedule_task_items',
    // 7A — solicitações de materiais
    'purchase_request_history', 'purchase_request_items', 'purchase_requests',
    // 7B — cotações e pedidos de compra
    'purchase_approvals', 'purchase_order_history', 'purchase_order_items', 'purchase_orders',
    'quotation_prices', 'quotation_suppliers', 'quotations',
    // 7C — recebimento e estoque
    'goods_receipt_items', 'goods_receipts', 'inventory_balances', 'inventory_items', 'inventory_movement_items', 'inventory_movements',
    'stock_adjustments', 'warehouses',
    // assinaturas da plataforma (organization_id, sem tenant_id)
    'platform_payment_settings', 'subscription_charges', 'subscription_invoices', 'subscription_payments', 'subscriptions',
    'email_change_requests',
    // IA assistiva (organization_id, sem tenant_id)
    'ai_suggestions', 'ai_usage_logs', 'platform_ai_settings',
    // 8A — financeiro
    'accounts_payable', 'accounts_receivable', 'financial_accounts', 'financial_categories', 'financial_transactions',
    // 8B — transferência entre contas
    'account_transfers',
    // 8C — centros de custo e rateio
    'cost_centers', 'title_allocations', 'payment_methods',
    // avisos (sino)
    'notifications',
    // plataforma: caixa postal e mensagens padrão
    'platform_mail_settings', 'platform_mail_templates',
    // bancos e agências (globais)
    'bank_branches', 'banks',
    // conciliação
    'bank_statement_lines', 'bank_statements',
];

function dbName(): string
{
    return DB::connection()->getDatabaseName();
}

it('cria exatamente as tabelas das Fases 1 a 4 (mais a tabela migrations)', function () {
    $tables = collect(DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ?', [dbName()]))
        ->pluck('t')->map(fn ($t) => strtolower($t))->reject(fn ($t) => $t === 'migrations')->sort()->values()->all();

    $expected = collect([...PHASE1_TABLES, ...PHASE2_TABLES, ...PHASE3_TABLES, ...PHASE4_TABLES, ...PHASE5_TABLES])->sort()->values()->all();

    expect($tables)->toBe($expected);
});

it('todas as tabelas possuem PRIMARY KEY (compatível com sql_require_primary_key=1)', function () {
    $semPk = DB::select(
        "SELECT t.table_name AS t FROM information_schema.tables t
         LEFT JOIN information_schema.table_constraints c
           ON c.table_schema = t.table_schema AND c.table_name = t.table_name AND c.constraint_type = 'PRIMARY KEY'
         WHERE t.table_schema = ? AND c.constraint_name IS NULL",
        [dbName()],
    );

    expect($semPk)->toBeEmpty();
});

it('todas as chaves estrangeiras são RESTRICT (nenhuma CASCADE/SET NULL)', function () {
    $diferentes = DB::select(
        "SELECT constraint_name AS c FROM information_schema.referential_constraints
         WHERE constraint_schema = ? AND (delete_rule <> 'RESTRICT' OR update_rule <> 'RESTRICT')",
        [dbName()],
    );

    expect($diferentes)->toBeEmpty();
});

it('users é global: não possui tenant_id', function () {
    $col = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = ? AND table_name = 'users' AND column_name = 'tenant_id'", [dbName()]);

    expect((int) $col->n)->toBe(0);
});

it('roles.tenant_id é NOT NULL e não há papéis globais possíveis', function () {
    $col = DB::selectOne("SELECT is_nullable AS n FROM information_schema.columns WHERE table_schema = ? AND table_name = 'roles' AND column_name = 'tenant_id'", [dbName()]);

    expect($col->n)->toBe('NO');
});

it('não existem triggers no esquema (D-22)', function () {
    $n = DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.triggers WHERE trigger_schema = ?', [dbName()]);

    expect((int) $n->n)->toBe(0);
});

it('as FKs compostas de isolamento existem', function () {
    $fks = collect(DB::select(
        'SELECT constraint_name AS c FROM information_schema.referential_constraints WHERE constraint_schema = ?',
        [dbName()],
    ))->pluck('c')->all();

    foreach (['fk_mhr_role', 'fk_mhr_member', 'fk_mhp_member', 'fk_pat_member', 'fk_ui_inviter', 'fk_ui_role', 'fk_ui_accepted'] as $fk) {
        expect($fks)->toContain($fk);
    }
});

it('os CHECK constraints estão ativos (e aplicados) e as colunas geradas existem', function () {
    foreach (['chk_users_status', 'chk_tenants_status', 'chk_tu_status', 'chk_mhr_type', 'chk_mhp_type', 'chk_pat_type', 'chk_ui_status', 'chk_ui_accepted'] as $chk) {
        $row = DB::selectOne('SELECT enforced AS e FROM information_schema.table_constraints WHERE constraint_schema = ? AND constraint_name = ?', [dbName(), $chk]);
        expect($row)->not->toBeNull("CHECK {$chk} ausente")->and($row->e)->toBe('YES');
    }

    $generated = collect(DB::select(
        "SELECT CONCAT(table_name, '.', column_name) AS c FROM information_schema.columns WHERE table_schema = ? AND generation_expression <> ''",
        [dbName()],
    ))->pluck('c')->sort()->values()->all();

    expect($generated)->toBe([
        'budget_bdi.scope_key', 'budgets.active_marker', 'companies.active_marker', 'company_addresses.main_marker', 'company_branch_addresses.main_marker',
        'company_branch_contacts.primary_marker', 'company_branches.active_marker', 'company_contacts.primary_marker', 'construction_diaries.active_marker',
        'customer_addresses.main_marker', 'customer_contacts.primary_marker', 'customers.active_marker',
        'employees.active_marker', 'equipment.active_marker', 'own_compositions.active_marker', 'project_addresses.main_marker', 'project_members.open_marker',
        'projects.active_marker', 'resource_groups.parent_key', 'resources.active_marker', 'subscriptions.active_organization_id',
        'supplier_addresses.main_marker', 'supplier_contacts.primary_marker', 'suppliers.active_marker',
        'tenant_domains.primary_marker', 'user_invitations.pending_email',
    ]);
});

it('audit_logs não possui updated_at e guarda microssegundos', function () {
    $updated = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = ? AND table_name = 'audit_logs' AND column_name = 'updated_at'", [dbName()]);
    $prec = DB::selectOne("SELECT datetime_precision AS p FROM information_schema.columns WHERE table_schema = ? AND table_name = 'audit_logs' AND column_name = 'created_at'", [dbName()]);

    expect((int) $updated->n)->toBe(0)->and((int) $prec->p)->toBe(6);
});

it('token_hash usa ascii_bin e email usa utf8mb4_0900_as_ci', function () {
    $hash = DB::selectOne("SELECT collation_name AS c FROM information_schema.columns WHERE table_schema = ? AND table_name = 'user_invitations' AND column_name = 'token_hash'", [dbName()]);
    $email = DB::selectOne("SELECT collation_name AS c FROM information_schema.columns WHERE table_schema = ? AND table_name = 'users' AND column_name = 'email'", [dbName()]);

    expect($hash->c)->toBe('ascii_bin')->and($email->c)->toBe('utf8mb4_0900_as_ci');
});
