<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contas a pagar (Fase 8A). Nunca se exclui: cancela com motivo. Uma linha por parcela (D-09). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts_payable', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('description', 200);
            $table->string('document_number', 60)->nullable();
            $table->uuid('installment_group');
            $table->unsignedSmallInteger('installment_number')->default(1);
            $table->unsignedSmallInteger('installments_total')->default(1);
            $table->date('issue_date');
            $table->date('due_date');
            $table->decimal('amount', 15, 2);
            $table->decimal('interest', 15, 2)->default(0);
            $table->decimal('penalty', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->string('status', 10)->default('open');
            $table->text('notes')->nullable();
            $table->string('cancel_reason', 1000)->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->unsignedBigInteger('canceled_by')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            RS::tenantKey($table, 'apay_tenant_id_unique');
            RS::ownerFk($table, 'company_id', 'companies', 'apay_company_fk');
            RS::ownerFk($table, 'supplier_id', 'suppliers', 'apay_party_fk');
            RS::ownerFk($table, 'project_id', 'projects', 'apay_project_fk');
            RS::ownerFk($table, 'contract_id', 'contracts', 'apay_contract_fk');
            RS::ownerFk($table, 'category_id', 'financial_categories', 'apay_category_fk');
            $table->foreign(['tenant_id', 'created_by'], 'apay_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'canceled_by'], 'apay_canceler_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'status', 'due_date'], 'apay_due_idx');
            $table->index(['tenant_id', 'supplier_id'], 'apay_party_idx');
            $table->index(['tenant_id', 'installment_group'], 'apay_group_idx');
        });

        DB::statement("ALTER TABLE accounts_payable ADD CONSTRAINT chk_apay_status CHECK (status IN ('open','partial','paid','canceled'))");
        DB::statement('ALTER TABLE accounts_payable ADD CONSTRAINT chk_apay_values CHECK (amount > 0 AND interest >= 0 AND penalty >= 0
            AND discount >= 0 AND amount_paid >= 0 AND amount + interest + penalty - discount - amount_paid >= 0)');
        DB::statement('ALTER TABLE accounts_payable ADD CONSTRAINT chk_apay_installment CHECK (installment_number >= 1 AND installment_number <= installments_total)');
        DB::statement("ALTER TABLE accounts_payable ADD CONSTRAINT chk_apay_canceled CHECK (
            (status = 'canceled' AND cancel_reason IS NOT NULL AND canceled_by IS NOT NULL AND canceled_at IS NOT NULL AND amount_paid = 0)
            OR (status <> 'canceled' AND cancel_reason IS NULL AND canceled_by IS NULL AND canceled_at IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts_payable');
    }
};
