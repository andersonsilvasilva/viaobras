<?php

namespace App\Providers;

use App\Models\AbsenceReason;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AccountTransfer;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\BudgetApproval;
use App\Models\BudgetBdi;
use App\Models\BudgetComposition;
use App\Models\BudgetCompositionItem;
use App\Models\BudgetGroup;
use App\Models\BudgetIndirectCost;
use App\Models\BudgetItem;
use App\Models\BudgetItemResource;
use App\Models\BudgetStatusHistory;
use App\Models\BudgetVersion;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\CompanyBranch;
use App\Models\CompanyBranchAddress;
use App\Models\CompanyBranchContact;
use App\Models\CompanyContact;
use App\Models\ConstructionDiary;
use App\Models\Contract;
use App\Models\ContractAddendum;
use App\Models\ContractAddendumItem;
use App\Models\ContractItem;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerContact;
use App\Models\Department;
use App\Models\DiaryAbsence;
use App\Models\DiaryActivity;
use App\Models\DiaryEquipment;
use App\Models\DiaryLabor;
use App\Models\DiaryMaterial;
use App\Models\DiaryOccurrence;
use App\Models\DiaryVisit;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentVersion;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeCertification;
use App\Models\EmployeeDocument;
use App\Models\EmployeePunch;
use App\Models\EpiItem;
use App\Models\Equipment;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\HrFolder;
use App\Models\HrFolderFile;
use App\Models\HrPayment;
use App\Models\HrPaymentAllocation;
use App\Models\HrPaymentItem;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementItem;
use App\Models\JobTitle;
use App\Models\Measurement;
use App\Models\MeasurementItem;
use App\Models\OwnComposition;
use App\Models\PaymentMethod;
use App\Models\PersonalAccessToken;
use App\Models\PlatformMailSetting;
use App\Models\PlatformMailTemplate;
use App\Models\Project;
use App\Models\ProjectAddress;
use App\Models\ProjectCalendarException;
use App\Models\ProjectMember;
use App\Models\ProjectPhase;
use App\Models\ProjectStatusHistory;
use App\Models\PurchaseApproval;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderHistory;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Quotation;
use App\Models\QuotationPrice;
use App\Models\QuotationSupplier;
use App\Models\ReferenceDataset;
use App\Models\ReportLayout;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Models\ResourceLaborCost;
use App\Models\Role;
use App\Models\Schedule;
use App\Models\ScheduleDependency;
use App\Models\ScheduleTask;
use App\Models\ScheduleTaskItem;
use App\Models\StockAdjustment;
use App\Models\Supplier;
use App\Models\SupplierAddress;
use App\Models\SupplierContact;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\UserCompany;
use App\Models\UserInvitation;
use App\Models\UserProjectAccess;
use App\Models\Warehouse;
use App\Models\WorkSchedule;
use App\Modules\Access\Console\BlockUserCommand;
use App\Modules\Access\Console\ExpireInvitationsCommand;
use App\Modules\Access\Console\ProvisionTenantCommand;
use App\Modules\Access\Console\SyncPermissionsCommand;
use App\Modules\Access\Console\SyncSystemRolesCommand;
use App\Modules\Access\Console\TenantStatusCommand;
use App\Modules\Access\Console\UnblockUserCommand;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Catalog\Console\CopySinapiResourcesCommand;
use App\Modules\Core\Health\DatabaseCheck;
use App\Modules\Core\Health\HealthReport;
use App\Modules\Core\Health\RedisCheck;
use App\Modules\Finance\Console\LoadBankBranchesCommand;
use App\Modules\Notifications\Console\SendFinanceDueCommand;
use App\Modules\Platform\Console\IssueSubscriptionInvoicesCommand;
use App\Modules\Platform\Console\ReconcileSubscriptionChargesCommand;
use App\Modules\Platform\Console\SeedTenantDefaultsCommand;
use App\Modules\Platform\Mail\PlainTextMail;
use App\Modules\Platform\Services\MailTemplates;
use App\Modules\Platform\Services\PlatformMailbox;
use App\Modules\References\Console\ImportReferencesCommand;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Uma instância por requisição/job (seguro para Octane/filas).
        $this->app->scoped(TenantContext::class);

        $this->app->bind(HealthReport::class, function ($app) {
            $checks = [$app->make(DatabaseCheck::class)];

            // Redis só é dependência quando algum driver o utiliza (Redis está adiado no ambiente local).
            if ($this->redisInUse()) {
                $checks[] = $app->make(RedisCheck::class);
            }

            return new HealthReport($checks);
        });
    }

    public function boot(): void
    {
        // RH: o controle diário de presença não mostra valores; quem lança presença (`hr.attendance`) não precisa de `hr.*`
        Gate::define('hr-attendance-view', fn (User $user) => $user->can('hr.attendance') || $user->can('hr.view'));
        Gate::define('hr-attendance-save', fn (User $user) => $user->can('hr.attendance') || $user->can('hr.manage'));

        // OBRIGATÓRIO (D-19): model_type/tokenable_type = 'user' satisfaz os CHECK das tabelas de acesso.
        // enforceMorphMap faz qualquer classe fora do mapa lançar erro em vez de gravar o nome completo.
        Relation::enforceMorphMap([
            'user' => User::class,
            'tenant' => Tenant::class,
            'tenant_user' => TenantUser::class,
            'tenant_domain' => TenantDomain::class,
            'tenant_setting' => TenantSetting::class,
            'role' => Role::class,
            'invitation' => UserInvitation::class,
            'token' => PersonalAccessToken::class,
            'audit_log' => AuditLog::class,
            // Fase 2 — os 4 primeiros são os únicos aceitos em document_links.linkable_type (CHECK)
            'company' => Company::class,
            'company_branch' => CompanyBranch::class,
            'customer' => Customer::class,
            'supplier' => Supplier::class,
            'unit_of_measure' => UnitOfMeasure::class,
            'document' => Document::class,
            'document_version' => DocumentVersion::class,
            'document_category' => DocumentCategory::class,
            'company_address' => CompanyAddress::class,
            'company_contact' => CompanyContact::class,
            'company_branch_address' => CompanyBranchAddress::class,
            'company_branch_contact' => CompanyBranchContact::class,
            'customer_address' => CustomerAddress::class,
            'customer_contact' => CustomerContact::class,
            'supplier_address' => SupplierAddress::class,
            'supplier_contact' => SupplierContact::class,
            // Fase 3 — equipes e obras
            'job_title' => JobTitle::class,
            'department' => Department::class,
            'resource_group' => ResourceGroup::class,
            'employee' => Employee::class,
            'epi_item' => EpiItem::class,
            'absence_reason' => AbsenceReason::class,
            'employee_certification' => EmployeeCertification::class,
            'employee_document' => EmployeeDocument::class,
            'employee_attendance' => EmployeeAttendance::class,
            'employee_punch' => EmployeePunch::class,
            'report_layout' => ReportLayout::class,
            'hr_folder' => HrFolder::class,
            'hr_folder_file' => HrFolderFile::class,
            'hr_payment' => HrPayment::class,
            'hr_payment_item' => HrPaymentItem::class,
            'hr_payment_allocation' => HrPaymentAllocation::class,
            'equipment' => Equipment::class,
            'project' => Project::class,
            'project_address' => ProjectAddress::class,
            'project_phase' => ProjectPhase::class,
            'project_status_history' => ProjectStatusHistory::class,
            'project_member' => ProjectMember::class,
            'user_project_access' => UserProjectAccess::class,
            'user_company' => UserCompany::class,
            // Fase 4 — referências (globais)
            'reference_dataset' => ReferenceDataset::class,
            // Fase 4B — orçamentos
            'budget' => Budget::class,
            'project_calendar_exception' => ProjectCalendarException::class,
            'work_schedule' => WorkSchedule::class,
            'contract' => Contract::class,
            'contract_item' => ContractItem::class,
            'contract_addendum' => ContractAddendum::class,
            'contract_addendum_item' => ContractAddendumItem::class,
            'measurement' => Measurement::class,
            'measurement_item' => MeasurementItem::class,
            'schedule' => Schedule::class,
            'schedule_task' => ScheduleTask::class,
            'schedule_dependency' => ScheduleDependency::class,
            // 6B — recursos do planejamento e composições próprias
            'schedule_task_item' => ScheduleTaskItem::class,
            'own_composition' => OwnComposition::class,
            'budget_version' => BudgetVersion::class,
            'budget_group' => BudgetGroup::class,
            'budget_item' => BudgetItem::class,
            'budget_bdi' => BudgetBdi::class,
            'budget_indirect_cost' => BudgetIndirectCost::class,
            'budget_composition' => BudgetComposition::class,
            'budget_composition_item' => BudgetCompositionItem::class,
            'budget_item_resource' => BudgetItemResource::class,
            'budget_approval' => BudgetApproval::class,
            'budget_status_history' => BudgetStatusHistory::class,
            // plataforma (sem tenant): caixa postal e mensagens padrão
            'platform_mail_setting' => PlatformMailSetting::class,
            'platform_mail_template' => PlatformMailTemplate::class,
            // Fase 7A — suprimentos
            'purchase_request' => PurchaseRequest::class,
            'purchase_request_item' => PurchaseRequestItem::class,
            // Fase 7B — cotações e pedidos
            'quotation' => Quotation::class,
            'quotation_supplier' => QuotationSupplier::class,
            'quotation_price' => QuotationPrice::class,
            'purchase_order' => PurchaseOrder::class,
            'purchase_order_item' => PurchaseOrderItem::class,
            'purchase_approval' => PurchaseApproval::class,
            'purchase_order_history' => PurchaseOrderHistory::class,
            'warehouse' => Warehouse::class,
            'inventory_item' => InventoryItem::class,
            'inventory_balance' => InventoryBalance::class,
            'inventory_movement' => InventoryMovement::class,
            'inventory_movement_item' => InventoryMovementItem::class,
            'goods_receipt' => GoodsReceipt::class,
            'goods_receipt_item' => GoodsReceiptItem::class,
            'stock_adjustment' => StockAdjustment::class,
            // Fase 8A — Financeiro
            'financial_category' => FinancialCategory::class,
            'cost_center' => CostCenter::class,
            'payment_method' => PaymentMethod::class,
            'financial_account' => FinancialAccount::class,
            'account_payable' => AccountPayable::class,
            'account_receivable' => AccountReceivable::class,
            'financial_transaction' => FinancialTransaction::class,
            'account_transfer' => AccountTransfer::class,
            // Fase 6C — RDO
            'construction_diary' => ConstructionDiary::class,
            'diary_labor' => DiaryLabor::class,
            'diary_equipment' => DiaryEquipment::class,
            'diary_activity' => DiaryActivity::class,
            'diary_material' => DiaryMaterial::class,
            'diary_occurrence' => DiaryOccurrence::class,
            'diary_visit' => DiaryVisit::class,
            'diary_absence' => DiaryAbsence::class,
            // Fase 4C — catálogo
            'resource' => Resource::class,
            'resource_labor_cost' => ResourceLaborCost::class,
        ]);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->configureRateLimiting();
        $this->configureMailLinks();
        // caixa postal configurada na tela da plataforma: aplicada quando o serviço de e-mail é criado
        $this->app->resolving('mail.manager', fn () => PlatformMailbox::applyActive());
        $this->auditExpiredTokenUse();

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncPermissionsCommand::class,
                SyncSystemRolesCommand::class,
                ImportReferencesCommand::class,
                LoadBankBranchesCommand::class,
                SendFinanceDueCommand::class,
                CopySinapiResourcesCommand::class,
                ProvisionTenantCommand::class,
                BlockUserCommand::class,
                UnblockUserCommand::class,
                TenantStatusCommand::class,
                ExpireInvitationsCommand::class,
                IssueSubscriptionInvoicesCommand::class,
                ReconcileSubscriptionChargesCommand::class,
                SeedTenantDefaultsCommand::class,
            ]);
        }
    }

    private function configureRateLimiting(): void
    {
        // Por e-mail+IP: freia força bruta sem permitir que um atacante trave a conta de outro IP.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(3)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
    }

    private function configureMailLinks(): void
    {
        // Link de recuperação aponta para o FRONTEND (SPA), não para a API.
        $url = fn ($user, string $token): string => rtrim(config('viaobras.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset());
        ResetPassword::createUrlUsing($url);

        // o assunto e o texto vêm das mensagens padrão da plataforma (D-P118)
        ResetPassword::toMailUsing(function ($user, string $token) use ($url) {
            $message = app(MailTemplates::class)->render('password_reset', [
                'nome' => $user->name,
                'link' => $url($user, $token),
                'validade' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutos',
            ]);

            return (new PlainTextMail($message['subject'], $message['body']))->to($user->getEmailForPasswordReset());
        });
    }

    /** Uso de token expirado negado ⇒ evento token.expired_use_denied (melhor esforço; nunca o valor do token). */
    private function auditExpiredTokenUse(): void
    {
        Sanctum::authenticateAccessTokensUsing(function (mixed $accessToken, bool $isValid): bool {
            if (! $isValid && $accessToken instanceof PersonalAccessToken) {
                $maxMinutes = (int) config('sanctum.expiration');
                $expired = $accessToken->expires_at?->isPast()
                    || ($maxMinutes > 0 && $accessToken->created_at?->lt(now()->subMinutes($maxMinutes)));

                if ($expired) {
                    app(AuditLogger::class)->recordBestEffort(
                        AuditEvent::TOKEN_EXPIRED_USE_DENIED,
                        tenantId: $accessToken->tenant_id,
                        userId: $accessToken->tokenable_id,
                        entityType: 'token',
                        entityId: $accessToken->getKey(),
                        metadata: ['token_id' => $accessToken->getKey()],
                    );
                }
            }

            return $isValid;
        });
    }

    private function redisInUse(): bool
    {
        return config('cache.default') === 'redis'
            || config('session.driver') === 'redis'
            || config('queue.default') === 'redis';
    }
}
