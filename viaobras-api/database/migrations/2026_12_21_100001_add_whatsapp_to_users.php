<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos por WhatsApp: o celular é da PESSOA (só dígitos, com 55) e as situações que ela quer receber ficam numa lista
 * (nulo ou vazio = nenhum aviso por WhatsApp). Sem celular, nada é enviado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('whatsapp_phone', 20)->nullable()->after('email');
            $table->json('whatsapp_types')->nullable()->after('whatsapp_phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_phone', 'whatsapp_types']);
        });
    }
};
