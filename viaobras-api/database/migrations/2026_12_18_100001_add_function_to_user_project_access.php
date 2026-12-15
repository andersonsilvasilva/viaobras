<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Função da pessoa NA OBRA (papel por obra, etapa 2): engenheiro, encarregado, financeiro, RH, compras ou almoxarife.
 * `is_automatic` marca o acesso criado sozinho para o responsável técnico e o encarregado cadastrados na obra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_project_access', function (Blueprint $table) {
            $table->string('project_function', 20)->nullable()->after('access_level');
            $table->boolean('is_automatic')->default(false)->after('project_function');
        });

        DB::statement("ALTER TABLE user_project_access ADD CONSTRAINT chk_upa_function CHECK (project_function IS NULL OR project_function IN ('engineer','foreman','finance','hr','purchasing','storekeeper'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE user_project_access DROP CONSTRAINT chk_upa_function');
        Schema::table('user_project_access', function (Blueprint $table) {
            $table->dropColumn(['project_function', 'is_automatic']);
        });
    }
};
