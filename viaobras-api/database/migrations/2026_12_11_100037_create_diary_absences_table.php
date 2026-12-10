<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ausências do RDO: quem faltou. A justificativa é a do controle diário do RH (`employee_attendances`);
 * `reason_name` é a cópia feita no envio, para o RDO enviado não mudar depois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diary_absences', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('diary_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('description', 200);
            $table->string('reason_name', 200)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'dabsence_tenant_id_unique');
            RS::ownerFk($table, 'diary_id', 'construction_diaries', 'dabsence_diary_fk');
            RS::ownerFk($table, 'employee_id', 'employees', 'dabsence_employee_fk');
            $table->unique(['tenant_id', 'diary_id', 'employee_id'], 'dabsence_employee_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diary_absences');
    }
};
