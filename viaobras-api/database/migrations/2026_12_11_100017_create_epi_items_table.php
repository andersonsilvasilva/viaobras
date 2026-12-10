<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RH: cadastro de EPIs (equipamentos de proteção individual) e uniformes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('epi_items', function (Blueprint $table) {
            RS::base($table);
            $table->string('name', 100);
            $table->string('unit', 10)->default('und');
            $table->string('status', 20)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'epi_tenant_id_unique');
            $table->unique(['tenant_id', 'name'], 'epi_tenant_name_unique');
        });

        RS::statusCheck('epi_items');
    }

    public function down(): void
    {
        Schema::dropIfExists('epi_items');
    }
};
