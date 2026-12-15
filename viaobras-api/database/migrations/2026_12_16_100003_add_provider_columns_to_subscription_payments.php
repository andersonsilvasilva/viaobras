<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A baixa automática guarda o número do pagamento no provedor (único: o mesmo aviso nunca dá baixa duas vezes) e as taxas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->string('external_id', 40)->nullable()->after('source');
            $table->decimal('fee_amount', 12, 2)->nullable()->after('external_id');
            $table->decimal('net_amount', 12, 2)->nullable()->after('fee_amount');
            $table->unique('external_id', 'spay_external_unique');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropUnique('spay_external_unique');
            $table->dropColumn(['external_id', 'fee_amount', 'net_amount']);
        });
    }
};
