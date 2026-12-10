<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RH: divisão do valor por obra (centro de custo). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_payment_allocations', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('project_id');
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            RS::tenantKey($table, 'hralloc_tenant_id_unique');
            RS::ownerFk($table, 'item_id', 'hr_payment_items', 'hralloc_item_fk');
            RS::ownerFk($table, 'project_id', 'projects', 'hralloc_project_fk');
            $table->unique(['tenant_id', 'item_id', 'project_id'], 'hralloc_project_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_payment_allocations');
    }
};
