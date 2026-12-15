<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Cobranças geradas no provedor de pagamento (PIX ou link) para uma cobrança da assinatura. Nada é apagado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_charges', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('invoice_id')->constrained('subscription_invoices')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->string('kind', 8);
            $table->unsignedSmallInteger('attempt');
            $table->decimal('amount', 12, 2);
            $table->string('status', 12)->default('pending');
            $table->string('provider_id', 60)->nullable();
            $table->text('qr_code')->nullable();
            $table->mediumText('qr_code_base64')->nullable();
            $table->string('checkout_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'kind', 'attempt'], 'schg_invoice_kind_attempt_unique');
            $table->index('provider_id', 'schg_provider_index');
        });

        DB::statement("ALTER TABLE subscription_charges ADD CONSTRAINT chk_schg_kind CHECK (kind IN ('pix','link'))");
        DB::statement("ALTER TABLE subscription_charges ADD CONSTRAINT chk_schg_status CHECK (status IN ('pending','paid','expired','cancelled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_charges');
    }
};
