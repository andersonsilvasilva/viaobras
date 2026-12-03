<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RDO — Relatório Diário de Obra (Fase 6C, FASE6C_MODELO.md). Um por obra e data; número sequencial por obra, nunca
 * reaproveitado (D-P140). Exclusão lógica SÓ do rascunho nunca enviado; aprovado não muda mais (regra da aplicação).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('construction_diaries', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('project_id');
            $table->unsignedInteger('number');
            $table->date('diary_date');
            $table->string('weather_morning', 10)->nullable();
            $table->string('weather_afternoon', 10)->nullable();
            $table->string('weather_night', 10)->nullable();
            $table->boolean('workable_morning')->default(true);
            $table->boolean('workable_afternoon')->default(true);
            $table->boolean('workable_night')->default(true);
            $table->json('productive_hours');
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('author_id');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            RS::softDeleteWithMarker($table);

            RS::tenantKey($table, 'diary_tenant_id_unique');
            $table->unique(['tenant_id', 'project_id', 'number'], 'diary_number_unique');
            $table->unique(['tenant_id', 'project_id', 'diary_date', 'active_marker'], 'diary_date_active');
            RS::ownerFk($table, 'project_id', 'projects', 'diary_project_fk');
            $table->foreign(['tenant_id', 'author_id'], 'diary_author_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'approved_by'], 'diary_approver_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'status'], 'diary_status_idx');
        });

        DB::statement("ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_status CHECK (status IN ('draft','submitted','approved'))");
        DB::statement("ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_weather CHECK ((weather_morning IS NULL OR weather_morning IN ('clear','cloudy','rain','none')) AND (weather_afternoon IS NULL OR weather_afternoon IN ('clear','cloudy','rain','none')) AND (weather_night IS NULL OR weather_night IN ('clear','cloudy','rain','none')))");
        DB::statement("ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_submitted CHECK (status = 'draft' OR submitted_at IS NOT NULL)");
        DB::statement("ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_approved CHECK ((status = 'approved') = (approved_by IS NOT NULL) AND (approved_by IS NULL) = (approved_at IS NULL))");
        DB::statement("ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_deleted CHECK (deleted_at IS NULL OR (status = 'draft' AND submitted_at IS NULL))");
        DB::statement('ALTER TABLE construction_diaries ADD CONSTRAINT chk_diary_number CHECK (number >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('construction_diaries');
    }
};
