<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Migration de AJUSTE (6C): o avanço vindo do RDO aponta o RDO (a coluna `diary_id` existe desde a 6A). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_progress_history', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'diary_id'], 'schprog_diary_fk')
                ->references(['tenant_id', 'id'])->on('construction_diaries')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('schedule_progress_history', function (Blueprint $table) {
            $table->dropForeign('schprog_diary_fk');
        });
    }
};
