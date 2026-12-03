<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Histórico de situação do RDO — só inserção (só o ConstructionDiaryWorkflow cria). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('construction_diary_history', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->string('action', 12);
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->unsignedBigInteger('changed_by');
            $table->string('reason', 1000)->nullable();
            $table->timestamp('changed_at', 6)->useCurrent();

            RS::tenantKey($table, 'diaryh_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'diaryh_diary_fk');
            $table->foreign(['tenant_id', 'changed_by'], 'diaryh_changer_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'diary_id', 'changed_at'], 'diaryh_diary_idx');
        });

        DB::statement("ALTER TABLE construction_diary_history ADD CONSTRAINT chk_diaryh_action CHECK (action IN ('submit','send_back','approve'))");
        DB::statement("ALTER TABLE construction_diary_history ADD CONSTRAINT chk_diaryh_from CHECK (from_status IN ('draft','submitted','approved'))");
        DB::statement("ALTER TABLE construction_diary_history ADD CONSTRAINT chk_diaryh_to CHECK (to_status IN ('draft','submitted','approved'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('construction_diary_history');
    }
};
