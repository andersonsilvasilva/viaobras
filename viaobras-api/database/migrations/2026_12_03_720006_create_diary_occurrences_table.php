<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Ocorrências e comentários gerais do RDO (6C). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_occurrences', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->string('kind', 12);
            $table->string('description', 2000);
            $table->string('impact', 500)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'doccurrence_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'doccurrence_diary_fk');
        });

        DB::statement("ALTER TABLE diary_occurrences ADD CONSTRAINT chk_doccurrence_kind CHECK (kind IN ('occurrence','comment'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_occurrences');
    }
};
