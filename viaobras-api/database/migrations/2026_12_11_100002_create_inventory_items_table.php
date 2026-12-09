<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Ficha de estoque do material do catálogo (Fase 7C, D-P163): nasce no primeiro recebimento, uma por material. Descrição e unidade são cópia (D-08). Estoque mínimo opcional. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('resource_id');
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'invitem_tenant_id_unique');
            $table->unique(['tenant_id', 'resource_id'], 'invitem_resource_unique');
            RS::ownerFk($table, 'resource_id', 'resources', 'invitem_resource_fk');
        });

        DB::statement('ALTER TABLE inventory_items ADD CONSTRAINT chk_invitem_min CHECK (min_stock IS NULL OR min_stock >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
