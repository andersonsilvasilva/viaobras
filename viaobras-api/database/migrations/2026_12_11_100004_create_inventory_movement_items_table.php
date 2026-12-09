<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Itens das movimentações (Fase 7C): quantidade ASSINADA (entrada +, saída −), nunca zero; custo unitário opcional. Só inclusão. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_movement_items', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('movement_id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            RS::tenantKey($table, 'invmovit_tenant_id_unique');
            RS::ownerFk($table, 'movement_id', 'inventory_movements', 'invmovit_movement_fk');
            RS::ownerFk($table, 'inventory_item_id', 'inventory_items', 'invmovit_item_fk');
            $table->index(['tenant_id', 'inventory_item_id'], 'invmovit_item_idx');
            $table->index(['tenant_id', 'movement_id'], 'invmovit_movement_idx');
        });

        DB::statement('ALTER TABLE inventory_movement_items ADD CONSTRAINT chk_invmovit_quantity CHECK (quantity <> 0)');
        DB::statement('ALTER TABLE inventory_movement_items ADD CONSTRAINT chk_invmovit_cost CHECK (unit_cost IS NULL OR unit_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movement_items');
    }
};
