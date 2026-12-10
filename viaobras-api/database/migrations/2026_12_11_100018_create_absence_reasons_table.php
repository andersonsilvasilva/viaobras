<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RH: justificativas de ausência (atestado médico etc.). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_reasons', function (Blueprint $table) {
            RS::base($table);
            $table->string('name', 100);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'absr_tenant_id_unique');
            $table->unique(['tenant_id', 'name'], 'absr_tenant_name_unique');
        });

        RS::statusCheck('absence_reasons');
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_reasons');
    }
};
