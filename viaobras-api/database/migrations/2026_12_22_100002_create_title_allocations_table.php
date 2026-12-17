<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rateio do título entre centros de custo (8C). Cada linha é um PERCENTUAL do valor do título (a soma é exatamente 100);
 * assim o rateio acompanha o título se o valor mudar. Título sem linhas = sem centro de custo. As linhas são trocadas
 * por inteiro (apaga e grava de novo), com auditoria do antes e do depois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('title_allocations', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('payable_id')->nullable();
            $table->unsignedBigInteger('receivable_id')->nullable();
            $table->unsignedBigInteger('cost_center_id');
            $table->decimal('percent', 5, 2);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            RS::tenantKey($table, 'tal_tenant_id_unique');
            RS::ownerFk($table, 'payable_id', 'accounts_payable', 'tal_payable_fk');
            RS::ownerFk($table, 'receivable_id', 'accounts_receivable', 'tal_receivable_fk');
            RS::ownerFk($table, 'cost_center_id', 'cost_centers', 'tal_center_fk');
            $table->unique(['payable_id', 'cost_center_id'], 'tal_payable_center_unique');
            $table->unique(['receivable_id', 'cost_center_id'], 'tal_receivable_center_unique');
            $table->index(['tenant_id', 'cost_center_id'], 'tal_center_idx');
        });

        DB::statement('ALTER TABLE title_allocations ADD CONSTRAINT chk_tal_percent CHECK (percent > 0 AND percent <= 100)');
        DB::statement('ALTER TABLE title_allocations ADD CONSTRAINT chk_tal_owner CHECK ((payable_id IS NULL) <> (receivable_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('title_allocations');
    }
};
