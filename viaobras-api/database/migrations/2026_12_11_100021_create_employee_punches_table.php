<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RH: folha de ponto, dois turnos por dia. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_punches', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->time('start_1')->nullable();
            $table->time('end_1')->nullable();
            $table->time('start_2')->nullable();
            $table->time('end_2')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'punch_tenant_id_unique');
            RS::ownerFk($table, 'employee_id', 'employees', 'punch_employee_fk');
            $table->unique(['tenant_id', 'employee_id', 'date'], 'punch_employee_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_punches');
    }
};
