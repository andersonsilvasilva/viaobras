<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centros de custo (8C): cadastro próprio da organização, independente da obra (ex.: Administração, Frota, Materiais).
 * Não se excluem: ficam inativos. O código é único na organização.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_centers', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('status', 10)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'cc_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'cc_code_unique');
        });

        RS::statusCheck('cost_centers');
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_centers');
    }
};
