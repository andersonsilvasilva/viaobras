<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Mão de obra do RDO (6C): funcionário da equipe da obra OU cargo com quantidade (D-P145). `description` é cópia do nome. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_labor', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('job_title_id')->nullable();
            $table->string('description', 200);
            $table->unsignedSmallInteger('headcount')->default(1);
            $table->decimal('hours', 4, 2)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dlabor_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dlabor_diary_fk');
            RS::ownerFk($table, 'employee_id', 'employees', 'dlabor_employee_fk');
            RS::ownerFk($table, 'job_title_id', 'job_titles', 'dlabor_job_title_fk');
            $table->unique(['tenant_id', 'diary_id', 'employee_id'], 'dlabor_employee_unique');
        });

        DB::statement('ALTER TABLE diary_labor ADD CONSTRAINT chk_dlabor_who CHECK ((employee_id IS NULL) <> (job_title_id IS NULL))');
        DB::statement('ALTER TABLE diary_labor ADD CONSTRAINT chk_dlabor_headcount CHECK (headcount >= 1 AND (employee_id IS NULL OR headcount = 1))');
        DB::statement('ALTER TABLE diary_labor ADD CONSTRAINT chk_dlabor_hours CHECK (hours IS NULL OR (hours > 0 AND hours <= 24))');
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_labor');
    }
};
