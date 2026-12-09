<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Preço unitário que cada fornecedor deu para cada item da solicitação. Sem linha = o fornecedor não cotou o item. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_prices', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('quotation_supplier_id');
            $table->unsignedBigInteger('request_item_id');
            $table->decimal('unit_price', 15, 4);
            $table->timestamps();

            RS::tenantKey($table, 'quopr_tenant_id_unique');
            $table->unique(['tenant_id', 'quotation_supplier_id', 'request_item_id'], 'quopr_unique');
            RS::ownerFk($table, 'quotation_supplier_id', 'quotation_suppliers', 'quopr_supplier_fk');
            RS::ownerFk($table, 'request_item_id', 'purchase_request_items', 'quopr_item_fk');
        });

        DB::statement('ALTER TABLE quotation_prices ADD CONSTRAINT chk_quopr_price CHECK (unit_price > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_prices');
    }
};
