<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contas financeiras da empresa (banco, caixa, cartão). O saldo é calculado das movimentações (D-09). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_accounts', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->string('name', 100);
            $table->string('kind', 10);
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->date('opening_date');
            $table->string('status', 10)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'facc_tenant_id_unique');
            RS::ownerFk($table, 'company_id', 'companies', 'facc_company_fk');
            $table->unique(['tenant_id', 'company_id', 'name'], 'facc_name_unique');
        });

        DB::statement("ALTER TABLE financial_accounts ADD CONSTRAINT chk_facc_kind CHECK (kind IN ('bank','cash','card'))");
        RS::statusCheck('financial_accounts');
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_accounts');
    }
};
