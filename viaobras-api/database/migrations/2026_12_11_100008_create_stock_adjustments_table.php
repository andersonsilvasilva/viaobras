<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Ajustes de estoque (Fase 7C, D-P169): contagem, perda, avaria ou correção, sempre com motivo. Perda, avaria ou diferença para menos esperam aprovação (`pending`); o resto vale na hora (`applied`). Quem criou pode aprovar, sinalizado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->string('reason', 12);
            $table->decimal('delta', 15, 4);
            $table->decimal('counted_quantity', 15, 4)->nullable();
            $table->string('status', 10)->default('pending');
            $table->string('notes', 1000);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->boolean('approved_by_creator')->default(false);
            $table->unsignedBigInteger('movement_id')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'stadj_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'stadj_code_unique');
            RS::ownerFk($table, 'warehouse_id', 'warehouses', 'stadj_warehouse_fk');
            RS::ownerFk($table, 'inventory_item_id', 'inventory_items', 'stadj_item_fk');
            RS::ownerFk($table, 'movement_id', 'inventory_movements', 'stadj_movement_fk');
            $table->foreign(['tenant_id', 'created_by'], 'stadj_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'decided_by'], 'stadj_decider_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'status'], 'stadj_status_idx');
        });

        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT chk_stadj_reason CHECK (reason IN ('count','loss','damage','correction'))");
        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT chk_stadj_status CHECK (status IN ('pending','applied','rejected'))");
        DB::statement('ALTER TABLE stock_adjustments ADD CONSTRAINT chk_stadj_delta CHECK (delta <> 0)');
        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT chk_stadj_decided CHECK (status <> 'rejected' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL))");
        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT chk_stadj_applied CHECK ((status = 'applied') = (movement_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
