<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Categorias de receita e despesa (Fase 8A, FASE8_MODELO.md). Não se excluem: ficam inativas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_categories', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('name', 100);
            $table->string('kind', 10);
            $table->string('status', 10)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'fcat_tenant_id_unique');
            $table->unique(['tenant_id', 'kind', 'name'], 'fcat_name_unique');
        });

        DB::statement("ALTER TABLE financial_categories ADD CONSTRAINT chk_fcat_kind CHECK (kind IN ('income','expense'))");
        RS::statusCheck('financial_categories');
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_categories');
    }
};
