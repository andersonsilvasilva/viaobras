<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Linhas do extrato. Cada movimento do banco entra uma vez por conta e concilia com uma movimentação. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('statement_id');
            $table->unsignedBigInteger('account_id');
            $table->string('fitid', 120);
            $table->date('posted_on');
            $table->decimal('amount', 15, 2); // com sinal: saída negativa
            $table->string('description', 200);
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'bsl_tenant_id_unique');
            RS::ownerFk($table, 'statement_id', 'bank_statements', 'bsl_statement_fk');
            RS::ownerFk($table, 'account_id', 'financial_accounts', 'bsl_account_fk');
            RS::ownerFk($table, 'transaction_id', 'financial_transactions', 'bsl_transaction_fk');
            $table->unique(['tenant_id', 'account_id', 'fitid'], 'bsl_fitid_unique');
            $table->unique(['tenant_id', 'transaction_id'], 'bsl_transaction_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
    }
};
