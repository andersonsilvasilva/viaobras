<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Depósitos (Fase 7C, FASE7C_MODELO.md D-P162): um por obra, criado sozinho no primeiro recebimento (`default_for_project_id` único por obra), mais os extras da empresa. Código ALM-NNN. Não se exclui: inativa. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('default_for_project_id')->nullable();
            $table->string('status', 10)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'wh_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'wh_code_unique');
            $table->unique(['tenant_id', 'default_for_project_id'], 'wh_default_project_unique');
            RS::ownerFk($table, 'company_id', 'companies', 'wh_company_fk');
            RS::ownerFk($table, 'project_id', 'projects', 'wh_project_fk');
            $table->index(['tenant_id', 'status'], 'wh_status_idx');
        });

        RS::statusCheck('warehouses');
        DB::statement('ALTER TABLE warehouses ADD CONSTRAINT chk_wh_default CHECK (default_for_project_id IS NULL OR default_for_project_id = project_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouses');
    }
};
