<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Quantidades do período por item do contrato. `value` = arred2(acumulado × preço) − arred2(anterior × preço), para fechar exato em 100%. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_items', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('contract_id');
            $table->unsignedBigInteger('measurement_id');
            $table->unsignedBigInteger('contract_item_id');
            $table->decimal('quantity_previous', 15, 4);
            $table->decimal('quantity_period', 15, 4);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('value', 15, 2);
            $table->timestamps();

            RS::tenantKey($table, 'msritem_tenant_id_unique');
            $table->unique(['tenant_id', 'measurement_id', 'contract_item_id'], 'msritem_item_unique');
            $table->foreign(['tenant_id', 'contract_id', 'measurement_id'], 'msritem_measurement_fk')
                ->references(['tenant_id', 'contract_id', 'id'])->on('measurements')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'contract_id', 'contract_item_id'], 'msritem_item_fk')
                ->references(['tenant_id', 'contract_id', 'id'])->on('contract_items')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE measurement_items ADD CONSTRAINT chk_msritem_values CHECK (quantity_previous >= 0
            AND quantity_period <> 0 AND quantity_previous + quantity_period >= 0 AND unit_price >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_items');
    }
};
