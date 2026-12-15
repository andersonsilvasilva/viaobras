<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Baixas das cobranças. Estornar marca a baixa como estornada (com motivo); o registro fica para sempre. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('invoice_id')->constrained('subscription_invoices')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->decimal('amount', 12, 2);
            $table->date('paid_on');
            $table->string('method', 12);
            $table->string('source', 12)->default('manual');
            $table->string('note', 300)->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason', 300)->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamps();

            $table->index('invoice_id', 'spay_invoice_index');
        });

        DB::statement("ALTER TABLE subscription_payments ADD CONSTRAINT chk_spay_method CHECK (method IN ('pix','card','boleto','transfer','cash','other'))");
        DB::statement("ALTER TABLE subscription_payments ADD CONSTRAINT chk_spay_source CHECK (source IN ('manual','mercadopago'))");
        DB::statement('ALTER TABLE subscription_payments ADD CONSTRAINT chk_spay_amount CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
