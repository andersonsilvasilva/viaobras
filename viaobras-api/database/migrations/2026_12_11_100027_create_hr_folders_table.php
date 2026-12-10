<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RH → Documentos: pastas (ex.: "Documentação Maria"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_folders', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->timestamps();

            RS::tenantKey($table, 'hrfolder_tenant_id_unique');
            $table->unique(['tenant_id', 'name'], 'hrfolder_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_folders');
    }
};
