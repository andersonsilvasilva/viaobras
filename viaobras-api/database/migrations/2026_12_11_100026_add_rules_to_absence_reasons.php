<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Justificativa de ausência: exige documento, abona a falta (sim, não ou a avaliar) e observações. */
return new class extends Migration
{
    private const COLUMNS = ['requires_document' => 'chk_absr_document', 'excuses_absence' => 'chk_absr_excuses'];

    public function up(): void
    {
        Schema::table('absence_reasons', function (Blueprint $table) {
            $table->string('requires_document', 10)->default('review')->after('name');
            $table->string('excuses_absence', 10)->default('review')->after('requires_document');
            $table->text('notes')->nullable()->after('excuses_absence');
        });

        foreach (self::COLUMNS as $column => $constraint) {
            DB::statement("ALTER TABLE absence_reasons ADD CONSTRAINT {$constraint} CHECK ({$column} IN ('yes','no','review'))");
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $constraint) {
            DB::statement("ALTER TABLE absence_reasons DROP CHECK {$constraint}");
        }
        Schema::table('absence_reasons', fn (Blueprint $table) => $table->dropColumn(['requires_document', 'excuses_absence', 'notes']));
    }
};
