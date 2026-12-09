<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Itens do recebimento (Fase 7C): quantidade que chegou e estado (ok, avariado, recusado). `inventory_item_id` só quando o material entrou no estoque (D-P163). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('receipt_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('inventory_item_id')->nullable();
            $table->decimal('quantity', 15, 4);
            $table->string('condition', 10)->default('ok');
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'grecit_tenant_id_unique');
            RS::ownerFk($table, 'receipt_id', 'goods_receipts', 'grecit_receipt_fk');
            RS::ownerFk($table, 'order_item_id', 'purchase_order_items', 'grecit_orderitem_fk');
            RS::ownerFk($table, 'inventory_item_id', 'inventory_items', 'grecit_invitem_fk');
            $table->index(['tenant_id', 'receipt_id'], 'grecit_receipt_idx');
            $table->index(['tenant_id', 'order_item_id'], 'grecit_orderitem_idx');
        });

        DB::statement('ALTER TABLE goods_receipt_items ADD CONSTRAINT chk_grecit_quantity CHECK (quantity > 0)');
        DB::statement("ALTER TABLE goods_receipt_items ADD CONSTRAINT chk_grecit_condition CHECK (`condition` IN ('ok','damaged','rejected'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_items');
    }
};
