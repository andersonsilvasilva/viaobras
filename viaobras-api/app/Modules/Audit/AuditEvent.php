<?php

namespace App\Modules\Audit;

/**
 * Catálogo de eventos de auditoria (formato dominio.acao). Fonte única — FASE1_MODELO.md §6.
 * Eventos de AUTORIZAÇÃO (tenant, convites, vínculos, papéis, permissões, tokens) são gravados na MESMA
 * transação da mudança. Eventos `auth.*` são melhor esforço.
 */
final class AuditEvent
{
    // Autenticação
    public const AUTH_LOGIN = 'auth.login';

    public const AUTH_LOGIN_FAILED = 'auth.login_failed';

    public const AUTH_LOGOUT = 'auth.logout';

    public const AUTH_PASSWORD_RESET_REQUESTED = 'auth.password_reset_requested';

    public const AUTH_PASSWORD_CHANGED = 'auth.password_changed';

    public const AUTH_SESSIONS_REVOKED = 'auth.sessions_revoked';

    public const AUTH_USER_BLOCKED = 'auth.user_blocked';

    public const AUTH_USER_UNBLOCKED = 'auth.user_unblocked';

    // Tenant
    public const TENANT_PROVISIONED = 'tenant.provisioned';

    public const TENANT_SELECTED = 'tenant.selected';

    public const TENANT_SELECTION_DENIED = 'tenant.selection_denied';

    public const TENANT_UPDATED = 'tenant.updated';

    public const TENANT_DELETED = 'tenant.deleted';

    public const TENANT_DEFAULTS_APPLIED = 'tenant.defaults_applied';

    public const ACCOUNT_EMAIL_CHANGE_REQUESTED = 'account.email_change_requested';

    public const ACCOUNT_EMAIL_CHANGED = 'account.email_changed';

    public const TENANT_SUSPENDED = 'tenant.suspended';

    public const TENANT_REACTIVATED = 'tenant.reactivated';

    // Convites
    public const INVITATION_CREATED = 'invitation.created';

    public const INVITATION_ACCEPTED = 'invitation.accepted';

    public const INVITATION_REVOKED = 'invitation.revoked';

    public const INVITATION_EXPIRED = 'invitation.expired';

    // Vínculos
    public const MEMBERSHIP_CREATED = 'membership.created';

    public const MEMBERSHIP_SUSPENDED = 'membership.suspended';

    public const MEMBERSHIP_REACTIVATED = 'membership.reactivated';

    public const MEMBERSHIP_REMOVED = 'membership.removed';

    // Papéis e permissões
    public const ROLE_CREATED = 'role.created';

    public const ROLE_UPDATED = 'role.updated';

    public const ROLE_DELETED = 'role.deleted';

    public const ROLE_ASSIGNED = 'role.assigned';

    public const ROLE_REVOKED = 'role.revoked';

    public const PERMISSION_GRANTED = 'permission.granted';

    public const PERMISSION_REVOKED = 'permission.revoked';

    // Tokens
    public const TOKEN_CREATED = 'token.created';

    public const TOKEN_REVOKED = 'token.revoked';

    public const TOKEN_EXPIRED_USE_DENIED = 'token.expired_use_denied';

    // Fase 2 — cadastros (entity_type = alias do morph map: company, customer, company_address…)
    public const REGISTRY_CREATED = 'registry.created';

    public const REGISTRY_UPDATED = 'registry.updated';

    public const REGISTRY_DELETED = 'registry.deleted';

    // Fase 2 — documentos
    public const DOCUMENT_CREATED = 'document.created';

    public const DOCUMENT_UPDATED = 'document.updated';

    public const DOCUMENT_VERSION_ADDED = 'document.version_added';

    public const DOCUMENT_LINKED = 'document.linked';

    public const DOCUMENT_UNLINKED = 'document.unlinked';

    public const DOCUMENT_PERMISSIONS_CHANGED = 'document.permissions_changed';

    public const DOCUMENT_URL_ISSUED = 'document.url_issued';

    // Fase 3 — obras (o CRUD de equipes e obras usa registry.*, com entity_type employee, equipment, project…)
    public const PROJECT_STATUS_CHANGED = 'project.status_changed';

    public const PROJECT_ACCESS_GRANTED = 'project.access_granted';

    public const PROJECT_ACCESS_REVOKED = 'project.access_revoked';

    // Fase 4 — referências técnicas (globais: tenant_id NULL)
    public const REFERENCE_IMPORTED = 'reference.imported';

    public const REFERENCE_ACTIVATED = 'reference.activated';

    // Fase 4B — fluxo do orçamento (o CRUD usa registry.*, com entity_type budget, budget_item…)
    public const BUDGET_SUBMITTED = 'budget.submitted';

    public const BUDGET_WITHDRAWN = 'budget.withdrawn';

    public const BUDGET_APPROVED = 'budget.approved';

    public const BUDGET_REJECTED = 'budget.rejected';

    public const BUDGET_REOPENED = 'budget.reopened';

    public const BUDGET_VERSION_CREATED = 'budget.version_created';

    // Fase 4D — relatório do orçamento (os dados saem do sistema: formato, partes e versão; o arquivo não é guardado)
    public const BUDGET_REPORT_EXPORTED = 'budget.report_exported';

    // Fase 4C — catálogo de insumos (CRUD em registry.*, entity_type resource)
    public const RESOURCE_IMPORTED = 'resource.imported';

    // Calendário e horários da obra (CRUD de exceções em registry.*, entity_type project_calendar_exception)
    public const CALENDAR_IMPORTED = 'calendar.imported';

    public const SCHEDULE_UPDATED = 'calendar.schedule_updated';

    public const SCHEDULE_RESET = 'calendar.schedule_reset';

    // Fase 5A — contratos (CRUD em registry.*, entity_type contract, contract_item, contract_addendum…)
    public const CONTRACT_STATUS_CHANGED = 'contract.status_changed';

    public const CONTRACT_ITEMS_GENERATED = 'contract.items_generated';

    public const CONTRACT_ADDENDUM_APPROVED = 'contract.addendum_approved';

    public const CONTRACT_ADDENDUM_CANCELED = 'contract.addendum_canceled';

    // Fase 5B — medições (CRUD em registry.*, entity_type measurement)
    public const MEASUREMENT_STATUS_CHANGED = 'measurement.status_changed';

    public const MEASUREMENT_BILLED = 'measurement.billed';

    // Fase 6A — planejamento (atividades e dependências em registry.*, entity_type schedule_task, schedule_dependency)
    public const SCHEDULE_CREATED = 'schedule.created';

    public const SCHEDULE_DELETED = 'schedule.deleted';

    public const SCHEDULE_BASELINE_CREATED = 'schedule.baseline_created';

    // 6B — custos trazidos do orçamento para as atividades (D-P93); os recursos em si auditam em registry.*
    public const SCHEDULE_COSTS_IMPORTED = 'schedule.costs_imported';

    // 6B — exportação do orçamento sintético (XLSX/PDF); o arquivo não é guardado
    public const SCHEDULE_EXPORTED = 'schedule.exported';

    // Fase 7A — solicitações de materiais (CRUD em registry.*, entity_type purchase_request e purchase_request_item)
    public const SUPPLIES_STATUS_CHANGED = 'supplies.status_changed';

    // Fase 7B — cotações e pedidos (CRUD em registry.*, entity_type quotation*, purchase_order*)
    public const QUOTATION_STATUS_CHANGED = 'quotation.status_changed';

    public const PURCHASE_ORDER_STATUS_CHANGED = 'purchase_order.status_changed';

    public const PURCHASE_ORDER_BILLED = 'purchase_order.billed';

    // Fase 7C — recebimento e estoque (CRUD de depósitos em registry.*)
    public const STOCK_RECEIPT_POSTED = 'stock.receipt_posted';

    public const STOCK_RECEIPT_CANCELED = 'stock.receipt_canceled';

    public const STOCK_MOVEMENT_POSTED = 'stock.movement_posted';

    public const STOCK_ADJUSTMENT_DECIDED = 'stock.adjustment_decided';

    // Fase 8A — Financeiro (CRUD em registry.*, entity_type financial_*, account_payable e account_receivable)
    public const FINANCE_TITLE_CANCELED = 'finance.title_canceled';

    public const FINANCE_SETTLED = 'finance.settled';

    public const FINANCE_REVERSED = 'finance.reversed';

    // Fase 8B — transferência entre contas
    public const FINANCE_TRANSFERRED = 'finance.transferred';

    public const FINANCE_TRANSFER_CANCELED = 'finance.transfer_canceled';

    /** O rateio do título entre centros de custo foi definido ou mudou (8C). */
    public const FINANCE_ALLOCATION_CHANGED = 'finance.allocation_changed';

    // Fase 6C — RDO (CRUD em registry.*, entity_type construction_diary e diary_*)
    public const DIARY_STATUS_CHANGED = 'diary.status_changed';

    // Plataforma — caixa postal e mensagens padrão (sem tenant; a senha nunca é registrada)
    public const PLATFORM_MAIL_UPDATED = 'platform.mail_updated';

    public const PLATFORM_MAIL_REVERTED = 'platform.mail_reverted';

    public const PLATFORM_MAIL_TESTED = 'platform.mail_tested';

    public const PLATFORM_MAIL_TEMPLATE_UPDATED = 'platform.mail_template_updated';

    public const PLATFORM_MAIL_TEMPLATE_RESTORED = 'platform.mail_template_restored';

    /** Plataforma desconectou o celular do WhatsApp do ViaObras. */
    public const WHATSAPP_DISCONNECTED = 'whatsapp.disconnected';

    // Backup da produção: pedidos feitos pela tela Plataforma → Backup
    public const BACKUP_REQUESTED = 'backup.requested';

    public const BACKUP_RESTORE_TEST_REQUESTED = 'backup.restore_test_requested';

    /** Assinaturas e cobranças da plataforma. */
    public const BILLING_SUBSCRIPTION_CREATED = 'billing.subscription_created';

    public const BILLING_SUBSCRIPTION_CANCELLED = 'billing.subscription_cancelled';

    public const BILLING_SUBSCRIPTION_DELETED = 'billing.subscription_deleted';

    public const BILLING_INVOICE_ISSUED = 'billing.invoice_issued';

    public const BILLING_INVOICE_CANCELLED = 'billing.invoice_cancelled';

    public const BILLING_PAYMENT_REGISTERED = 'billing.payment_registered';

    public const BILLING_PAYMENT_REVERSED = 'billing.payment_reversed';

    public const BILLING_PROVIDER_CONFIGURED = 'billing.provider_configured';

    public const BILLING_PROVIDER_REMOVED = 'billing.provider_removed';

    public const BILLING_CHARGE_CREATED = 'billing.charge_created';

    public const BILLING_CHARGE_SENT = 'billing.charge_sent';

    public const BILLING_PAYMENT_RECEIVED = 'billing.payment_received';

    public const BILLING_PAYMENT_DIVERGENT = 'billing.payment_divergent';

    public const AI_PROVIDER_CONFIGURED = 'ai.provider_configured';

    public const AI_PROVIDER_REMOVED = 'ai.provider_removed';

    public const AI_SCHEDULE_PROPOSED = 'ai.schedule_proposed';

    public const AI_SCHEDULE_APPLIED = 'ai.schedule_applied';

    public const AI_SCHEDULE_DISCARDED = 'ai.schedule_discarded';

    /** Eventos da IA assistiva (cobertura verificada pelos testes da IA). @return list<string> */
    public static function ai(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'ai.')));
    }

    /** Eventos do Financeiro (cobertura verificada pelos testes do Financeiro). @return list<string> */
    public static function finance(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'finance.')));
    }

    /** Eventos das medições (cobertura verificada pelos testes das medições). @return list<string> */
    public static function measurements(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'measurement.')));
    }

    /** Troca do e-mail de acesso pelo usuário (cobertura verificada pelos testes de troca de e-mail). @return list<string> */
    public static function account(): array
    {
        return [self::ACCOUNT_EMAIL_CHANGE_REQUESTED, self::ACCOUNT_EMAIL_CHANGED];
    }

    /** Exclusão de organização sem uso, pela plataforma (cobertura verificada pelos testes de organizações). @return list<string> */
    public static function organizations(): array
    {
        return [self::TENANT_DELETED, self::TENANT_DEFAULTS_APPLIED];
    }

    /** @return list<string> */
    public static function whatsapp(): array
    {
        return [self::WHATSAPP_DISCONNECTED];
    }

    /** Pedidos de backup e de teste de restauração (cobertura verificada pelos testes de backup). @return list<string> */
    public static function backup(): array
    {
        return [self::BACKUP_REQUESTED, self::BACKUP_RESTORE_TEST_REQUESTED];
    }

    /** Eventos de assinaturas e cobranças (cobertura verificada pelos testes de assinaturas). @return list<string> */
    public static function billing(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'billing.')));
    }

    /** Eventos da administração da plataforma (cobertura verificada pelos testes de e-mail). @return list<string> */
    public static function platform(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'platform.')));
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }

    /** Eventos da Fase 2 (cobertura verificada pelos testes do módulo de cadastros). @return list<string> */
    public static function phase2(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'registry.') || str_starts_with($e, 'document.')));
    }

    /** Eventos próprios da Fase 3 (cobertura verificada pelos testes de obras). @return list<string> */
    public static function phase3(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'project.')));
    }

    /** Eventos da Fase 4 (cobertura verificada pelos testes de referências/orçamentos). @return list<string> */
    public static function phase4(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'reference.') || str_starts_with($e, 'budget.') || str_starts_with($e, 'resource.')));
    }

    /** Eventos da Fase 5 (cobertura verificada pelos testes de contratos). @return list<string> */
    public static function phase5(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'contract.')));
    }

    /** Eventos da Fase 6 (cobertura verificada pelos testes do planejamento). @return list<string> */
    public static function phase6(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'schedule.')));
    }

    /** Eventos do RDO (cobertura verificada pelos testes do diário). @return list<string> */
    public static function diary(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'diary.')));
    }

    /** Eventos da Fase 7 (cobertura verificada pelos testes de suprimentos). @return list<string> */
    public static function phase7(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'supplies.')));
    }

    /** Eventos de cotações e pedidos de compra, Fase 7B (cobertura verificada pelos testes do módulo). @return list<string> */
    public static function purchasing(): array
    {
        return [self::QUOTATION_STATUS_CHANGED, self::PURCHASE_ORDER_STATUS_CHANGED, self::PURCHASE_ORDER_BILLED];
    }

    /** Eventos de recebimento e estoque, Fase 7C (cobertura verificada pelos testes do módulo). @return list<string> */
    public static function stock(): array
    {
        return [self::STOCK_RECEIPT_POSTED, self::STOCK_RECEIPT_CANCELED, self::STOCK_MOVEMENT_POSTED, self::STOCK_ADJUSTMENT_DECIDED];
    }

    /** Eventos do calendário e dos horários da obra (cobertura verificada pelos testes do calendário). @return list<string> */
    public static function calendar(): array
    {
        return array_values(array_filter(self::all(), fn (string $e) => str_starts_with($e, 'calendar.')));
    }
}
