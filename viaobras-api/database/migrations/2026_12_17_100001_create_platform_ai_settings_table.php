<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Credencial da IA da plataforma (uma linha por provedor): a chave fica cifrada e nunca volta para a tela. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->text('api_key');
            $table->string('model', 60);
            $table->boolean('active')->default(true);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_ai_settings');
    }
};
