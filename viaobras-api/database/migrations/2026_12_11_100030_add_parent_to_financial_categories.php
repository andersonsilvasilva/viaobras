<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Subcategorias financeiras (até 3 níveis). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_id')->nullable()->after('tenant_id');
            RS::ownerFk($table, 'parent_id', 'financial_categories', 'fcat_parent_fk');
        });
    }

    public function down(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->dropForeign('fcat_parent_fk');
            $table->dropIndex('fcat_parent_fk');
            $table->dropColumn('parent_id');
        });
    }
};
