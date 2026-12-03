<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Movimentações realizadas — SÓ INSERÇÃO (D-09). Correção é estorno (`reversal` com `reverses_id`, um por movimento). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transactions', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('account_id');
            $table->string('kind', 10);
            $table->string('direction', 3);
            $table->unsignedBigInteger('payable_id')->nullable();
            $table->unsignedBigInteger('receivable_id')->nullable();
            $table->string('method', 10)->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('interest', 15, 2)->default(0);
            $table->decimal('penalty', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->date('occurred_on');
            $table->unsignedBigInteger('reverses_id')->nullable();
            $table->string('reason', 1000)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at', 6)->useCurrent();

            RS::tenantKey($table, 'ftx_tenant_id_unique');
            RS::ownerFk($table, 'company_id', 'companies', 'ftx_company_fk');
            RS::ownerFk($table, 'account_id', 'financial_accounts', 'ftx_account_fk');
            RS::ownerFk($table, 'payable_id', 'accounts_payable', 'ftx_payable_fk');
            RS::ownerFk($table, 'receivable_id', 'accounts_receivable', 'ftx_receivable_fk');
            RS::ownerFk($table, 'reverses_id', 'financial_transactions', 'ftx_reverses_fk');
            $table->foreign(['tenant_id', 'created_by'], 'ftx_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['tenant_id', 'reverses_id'], 'ftx_one_reversal');
            $table->index(['tenant_id', 'account_id', 'occurred_on'], 'ftx_account_idx');
        });

        DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_kind CHECK (kind IN ('payment','receipt','reversal'))");
        DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_direction CHECK (direction IN ('in','out'))");
        DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_method CHECK (method IS NULL OR method IN ('pix','boleto','transfer','card','cash','check'))");
        DB::statement('ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_values CHECK (amount > 0 AND interest >= 0 AND penalty >= 0 AND discount >= 0)');
        // exatamente um título por movimento
        DB::statement('ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_title CHECK ((payable_id IS NULL) <> (receivable_id IS NULL))');
        DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT chk_ftx_reversal CHECK ((kind = 'reversal') = (reverses_id IS NOT NULL)
            AND (kind <> 'reversal' OR reason IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
    }
};
