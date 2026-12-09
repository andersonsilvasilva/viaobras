<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Itens do pedido: descrição, unidade, quantidade e preço COPIADOS no momento do pedido (a solicitação e a cotação
 * podem mudar depois sem alterar o que foi comprado). Só mudam em rascunho (regra da aplicação).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_items', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('request_item_id');
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('total_value', 15, 2);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            RS::tenantKey($table, 'pordit_tenant_id_unique');
            RS::ownerFk($table, 'order_id', 'purchase_orders', 'pordit_order_fk');
            RS::ownerFk($table, 'request_item_id', 'purchase_request_items', 'pordit_item_fk');
            $table->index(['tenant_id', 'order_id', 'sort_order'], 'pordit_order_idx');
        });

        DB::statement('ALTER TABLE purchase_order_items ADD CONSTRAINT chk_pordit_values CHECK (quantity > 0 AND unit_price > 0 AND total_value > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
    }
};
