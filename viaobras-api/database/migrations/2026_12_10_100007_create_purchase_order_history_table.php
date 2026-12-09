<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Histórico de situação do pedido — append-only (só o PurchaseOrderWorkflow cria). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_history', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('order_id');
            $table->string('action', 20);
            $table->string('from_status', 10);
            $table->string('to_status', 10);
            $table->unsignedBigInteger('changed_by');
            $table->string('reason', 1000)->nullable();
            $table->timestamp('changed_at', 6)->useCurrent();

            RS::tenantKey($table, 'pordh_tenant_id_unique');
            RS::ownerFk($table, 'order_id', 'purchase_orders', 'pordh_order_fk');
            $table->foreign(['tenant_id', 'changed_by'], 'pordh_changer_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'order_id', 'changed_at'], 'pordh_order_idx');
        });

        $states = "'draft','pending','approved','issued','rejected','canceled'";
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_to CHECK (to_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_from CHECK (from_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_action CHECK (action IN ('submit','approve_level_1','approve','send_back','reject','issue','cancel'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_history');
    }
};
