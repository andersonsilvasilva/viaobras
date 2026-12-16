<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transferência entre contas da MESMA empresa (8B). Não é receita nem despesa: só move saldo de uma conta para outra.
 * Não se exclui: cancela com motivo (o saldo volta). O saldo das contas soma as transferências não canceladas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_transfers', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('from_account_id');
            $table->unsignedBigInteger('to_account_id');
            $table->decimal('amount', 15, 2);
            $table->date('occurred_on');
            $table->string('description', 300)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('canceled_at', 6)->nullable();
            $table->unsignedBigInteger('canceled_by')->nullable();
            $table->string('cancel_reason', 1000)->nullable();

            RS::tenantKey($table, 'atr_tenant_id_unique');
            RS::ownerFk($table, 'company_id', 'companies', 'atr_company_fk');
            RS::ownerFk($table, 'from_account_id', 'financial_accounts', 'atr_from_fk');
            RS::ownerFk($table, 'to_account_id', 'financial_accounts', 'atr_to_fk');
            $table->foreign(['tenant_id', 'created_by'], 'atr_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'canceled_by'], 'atr_canceler_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'occurred_on'], 'atr_date_idx');
        });

        DB::statement('ALTER TABLE account_transfers ADD CONSTRAINT chk_atr_amount CHECK (amount > 0)');
        DB::statement('ALTER TABLE account_transfers ADD CONSTRAINT chk_atr_accounts CHECK (from_account_id <> to_account_id)');
        DB::statement('ALTER TABLE account_transfers ADD CONSTRAINT chk_atr_cancel CHECK ((canceled_at IS NULL) = (cancel_reason IS NULL) AND (canceled_at IS NULL) = (canceled_by IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_transfers');
    }
};
