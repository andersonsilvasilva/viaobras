<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Atividades executadas e paralisadas do RDO (6C). `quantity`/`percent` são o EXECUTADO NO DIA (D-P142);
 * `applied_percent` é o que a aprovação somou ao cronograma. `task_id` é solto se a atividade for excluída (D-P144).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_activities', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->unsignedBigInteger('task_id')->nullable();
            $table->string('description', 300);
            $table->string('status', 10);
            $table->string('mode', 10)->nullable();
            $table->decimal('quantity', 15, 4)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('applied_percent', 5, 2)->nullable();
            $table->string('reason', 1000)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dactivity_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dactivity_diary_fk');
            RS::ownerFk($table, 'task_id', 'schedule_tasks', 'dactivity_task_fk');
            $table->unique(['tenant_id', 'diary_id', 'task_id', 'status'], 'dactivity_task_unique');
        });

        DB::statement("ALTER TABLE diary_activities ADD CONSTRAINT chk_dactivity_status CHECK (status IN ('executed','paralyzed'))");
        DB::statement("ALTER TABLE diary_activities ADD CONSTRAINT chk_dactivity_mode CHECK (mode IS NULL OR mode IN ('quantity','percent'))");
        DB::statement("ALTER TABLE diary_activities ADD CONSTRAINT chk_dactivity_executed CHECK (status <> 'executed' OR (mode IS NOT NULL AND ((mode = 'quantity' AND quantity IS NOT NULL AND quantity > 0 AND percent IS NULL) OR (mode = 'percent' AND percent IS NOT NULL AND percent > 0 AND percent <= 100 AND quantity IS NULL))))");
        DB::statement("ALTER TABLE diary_activities ADD CONSTRAINT chk_dactivity_paralyzed CHECK (status <> 'paralyzed' OR (reason IS NOT NULL AND mode IS NULL AND quantity IS NULL AND percent IS NULL AND applied_percent IS NULL))");
        DB::statement('ALTER TABLE diary_activities ADD CONSTRAINT chk_dactivity_applied CHECK (applied_percent IS NULL OR applied_percent BETWEEN 0 AND 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_activities');
    }
};
