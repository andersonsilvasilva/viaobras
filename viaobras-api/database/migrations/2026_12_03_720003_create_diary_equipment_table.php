<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Equipamentos do RDO (6C): do cadastro da empresa (nome copiado) ou digitado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_equipment', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->unsignedBigInteger('equipment_id')->nullable();
            $table->string('description', 200);
            $table->decimal('hours_used', 4, 2)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dequip_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dequip_diary_fk');
            RS::ownerFk($table, 'equipment_id', 'equipment', 'dequip_equipment_fk');
        });

        DB::statement('ALTER TABLE diary_equipment ADD CONSTRAINT chk_dequip_hours CHECK (hours_used IS NULL OR (hours_used > 0 AND hours_used <= 24))');
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_equipment');
    }
};
