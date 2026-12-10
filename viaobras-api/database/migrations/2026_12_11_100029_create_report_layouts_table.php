<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Relatórios gerenciais montados pela organização: grupos com categorias e impostos (`structure`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_layouts', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('name', 100);
            $table->json('structure');
            // como mostrar o que foi retido: detail = em linhas de imposto
            $table->string('income_tax', 10)->default('detail');
            $table->string('expense_tax', 10)->default('gross');
            $table->timestamps();

            RS::tenantKey($table, 'rlayout_tenant_id_unique');
            $table->unique(['tenant_id', 'name'], 'rlayout_name_unique');
        });

        DB::statement("ALTER TABLE report_layouts ADD CONSTRAINT chk_rlayout_income CHECK (income_tax IN ('detail','net'))");
        DB::statement("ALTER TABLE report_layouts ADD CONSTRAINT chk_rlayout_expense CHECK (expense_tax IN ('detail','gross'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('report_layouts');
    }
};
