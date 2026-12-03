<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Visitas do RDO (6C). Dado pessoal: só nome, empresa, motivo e horários, sem documento (D-P146, LGPD). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_visits', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->string('visitor_name', 150);
            $table->string('organization', 150)->nullable();
            $table->string('purpose', 300)->nullable();
            $table->time('arrived_at')->nullable();
            $table->time('left_at')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dvisit_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dvisit_diary_fk');
        });

        DB::statement('ALTER TABLE diary_visits ADD CONSTRAINT chk_dvisit_times CHECK (left_at IS NULL OR arrived_at IS NULL OR left_at >= arrived_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_visits');
    }
};
