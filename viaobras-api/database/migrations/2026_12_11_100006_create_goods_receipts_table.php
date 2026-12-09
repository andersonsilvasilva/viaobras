<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Recebimentos de material (Fase 7C, D-P164/D-P166): de um pedido emitido, em partes ou de uma vez, com nota fiscal. Código REC-NNN/AAAA. Estorno com motivo (a movimentação de entrada é desfeita por outra, nunca apagada). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('movement_id')->nullable();
            $table->date('received_on');
            $table->string('invoice_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 10)->default('posted');
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('canceled_by')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->string('cancel_reason', 1000)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'grec_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'grec_code_unique');
            RS::ownerFk($table, 'order_id', 'purchase_orders', 'grec_order_fk');
            RS::ownerFk($table, 'warehouse_id', 'warehouses', 'grec_warehouse_fk');
            RS::ownerFk($table, 'movement_id', 'inventory_movements', 'grec_movement_fk');
            $table->foreign(['tenant_id', 'created_by'], 'grec_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'canceled_by'], 'grec_canceler_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'order_id'], 'grec_order_idx');
        });

        DB::statement("ALTER TABLE goods_receipts ADD CONSTRAINT chk_grec_status CHECK (status IN ('posted','canceled'))");
        DB::statement("ALTER TABLE goods_receipts ADD CONSTRAINT chk_grec_canceled CHECK ((status = 'canceled') = (canceled_at IS NOT NULL AND canceled_by IS NOT NULL AND cancel_reason IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipts');
    }
};
