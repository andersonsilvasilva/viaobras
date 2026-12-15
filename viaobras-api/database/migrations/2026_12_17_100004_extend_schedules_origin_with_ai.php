<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Planejamento criado a partir de sugestão da IA (aprovada pela pessoa): nova origem `ai`. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE schedules DROP CHECK chk_sched_origin');
        DB::statement("ALTER TABLE schedules ADD CONSTRAINT chk_sched_origin CHECK (origin IN ('budget','spreadsheet','blank','ai'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE schedules DROP CHECK chk_sched_origin');
        DB::statement("ALTER TABLE schedules ADD CONSTRAINT chk_sched_origin CHECK (origin IN ('budget','spreadsheet','blank'))");
    }
};
