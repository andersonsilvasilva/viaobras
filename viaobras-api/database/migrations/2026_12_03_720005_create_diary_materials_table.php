<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Materiais recebidos e utilizados (6C): do catálogo (nome e unidade copiados, D-08) ou digitados. Recebido pode
 * apontar fornecedor e item de solicitação (D-P147) — não atende a solicitação nem movimenta estoque.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_materials', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->string('movement', 10);
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('quantity', 15, 4);
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('purchase_request_item_id')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dmaterial_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dmaterial_diary_fk');
            RS::ownerFk($table, 'resource_id', 'resources', 'dmaterial_resource_fk');
            RS::ownerFk($table, 'supplier_id', 'suppliers', 'dmaterial_supplier_fk');
            RS::ownerFk($table, 'purchase_request_item_id', 'purchase_request_items', 'dmaterial_request_item_fk');
        });

        DB::statement("ALTER TABLE diary_materials ADD CONSTRAINT chk_dmaterial_movement CHECK (movement IN ('received','used'))");
        DB::statement('ALTER TABLE diary_materials ADD CONSTRAINT chk_dmaterial_quantity CHECK (quantity > 0)');
        DB::statement("ALTER TABLE diary_materials ADD CONSTRAINT chk_dmaterial_received CHECK (movement = 'received' OR (supplier_id IS NULL AND purchase_request_item_id IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_materials');
    }
};
