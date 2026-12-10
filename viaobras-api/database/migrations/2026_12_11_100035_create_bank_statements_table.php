<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Extrato bancário importado (arquivo OFX) para conciliação. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('account_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('file_name', 200);
            $table->string('status', 10)->default('open');
            $table->timestamps();

            RS::tenantKey($table, 'bstm_tenant_id_unique');
            RS::ownerFk($table, 'account_id', 'financial_accounts', 'bstm_account_fk');
        });

        DB::statement("ALTER TABLE bank_statements ADD CONSTRAINT chk_bstm_status CHECK (status IN ('open','finished'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statements');
    }
};
