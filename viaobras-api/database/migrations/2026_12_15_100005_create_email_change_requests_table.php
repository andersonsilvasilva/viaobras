<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pedidos de troca do e-mail de acesso: só o hash do token fica guardado; o link vale uma vez e por tempo limitado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->string('new_email', 190);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index('user_id', 'ecr_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_change_requests');
    }
};
