<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Saldo por depósito e material (Fase 7C): projeção das movimentações, atualizada na MESMA transação (StockLedger) e reconstruível. Nunca negativo (D-P167). Custo médio ponderado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_balances', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('average_cost', 15, 4)->default(0);
            $table->timestamps();

            RS::tenantKey($table, 'invbal_tenant_id_unique');
            $table->unique(['tenant_id', 'warehouse_id', 'inventory_item_id'], 'invbal_unique');
            RS::ownerFk($table, 'warehouse_id', 'warehouses', 'invbal_warehouse_fk');
            RS::ownerFk($table, 'inventory_item_id', 'inventory_items', 'invbal_item_fk');
        });

        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT chk_invbal_values CHECK (quantity >= 0 AND average_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_balances');
    }
};
