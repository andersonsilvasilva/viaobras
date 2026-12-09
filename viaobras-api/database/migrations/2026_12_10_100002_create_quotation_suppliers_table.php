<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fornecedores convidados a cotar (D-P157: só do cadastro) com prazo e condições da proposta de cada um. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_suppliers', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->string('payment_terms', 200)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'quosup_tenant_id_unique');
            $table->unique(['tenant_id', 'quotation_id', 'supplier_id'], 'quosup_unique');
            RS::ownerFk($table, 'quotation_id', 'quotations', 'quosup_quotation_fk');
            RS::ownerFk($table, 'supplier_id', 'suppliers', 'quosup_supplier_fk');
        });

        DB::statement('ALTER TABLE quotation_suppliers ADD CONSTRAINT chk_quosup_days CHECK (delivery_days IS NULL OR delivery_days <= 3650)');
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_suppliers');
    }
};
