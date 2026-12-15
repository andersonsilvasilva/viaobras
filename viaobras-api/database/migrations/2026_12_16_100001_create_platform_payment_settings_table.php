<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Credenciais do provedor de pagamento da plataforma (Mercado Pago): uma linha por provedor, tudo cifrado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_payment_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->text('access_token');
            $table->text('webhook_secret')->nullable();
            $table->string('account_label', 120)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_payment_settings');
    }
};
