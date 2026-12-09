<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de compra (Fase 7B, FASE7B_MODELO.md). Um pedido = um fornecedor, de uma solicitação, com ou sem cotação
 * (D-P158). Código PED-NNN/AAAA. O limite de dois níveis é GRAVADO no envio (D-P153): mudar a configuração depois não
 * muda um pedido que já está em aprovação. Exclusão lógica SÓ do rascunho nunca enviado. A situação só muda pelo
 * PurchaseOrderWorkflow; o título do Financeiro só pelo PurchaseOrderBilling (D-P156).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('quotation_id')->nullable();
            $table->string('status', 10)->default('draft');
            $table->decimal('total_value', 15, 2)->default(0);
            $table->boolean('two_levels')->default(false);
            $table->decimal('two_levels_limit', 15, 2)->nullable();
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->string('payment_terms', 200)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('submitted_at')->nullable();
            $table->date('issued_on')->nullable();
            $table->unsignedBigInteger('payable_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            RS::tenantKey($table, 'pord_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'pord_code_unique');
            RS::ownerFk($table, 'project_id', 'projects', 'pord_project_fk');
            RS::ownerFk($table, 'request_id', 'purchase_requests', 'pord_request_fk');
            RS::ownerFk($table, 'supplier_id', 'suppliers', 'pord_supplier_fk');
            RS::ownerFk($table, 'quotation_id', 'quotations', 'pord_quotation_fk');
            RS::ownerFk($table, 'payable_id', 'accounts_payable', 'pord_payable_fk');
            $table->foreign(['tenant_id', 'created_by'], 'pord_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'status'], 'pord_status_idx');
            $table->index(['tenant_id', 'request_id'], 'pord_request_idx');
        });

        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_status CHECK (status IN ('draft','pending','approved','issued','rejected','canceled'))");
        DB::statement('ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_total CHECK (total_value >= 0)');
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_submitted CHECK (status IN ('draft','canceled') OR submitted_at IS NOT NULL)");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_issued CHECK (status <> 'issued' OR issued_on IS NOT NULL)");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_payable CHECK (payable_id IS NULL OR status IN ('approved','issued','canceled'))");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_deleted CHECK (deleted_at IS NULL OR (status = 'draft' AND submitted_at IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
