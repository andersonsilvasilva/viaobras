<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos dentro do sistema (sino). Um aviso é de UMA pessoa em UMA organização. `dedupe_key` impede o mesmo aviso
 * duas vezes (ex.: resumo diário do Financeiro). Avisos lidos e antigos são apagados pela rotina diária.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('type', 60);
            $table->string('title', 200);
            $table->string('body', 500)->nullable();
            $table->string('link', 300)->nullable();
            $table->string('dedupe_key', 120)->nullable();
            $table->timestamp('read_at', 6)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            RS::tenantKey($table, 'ntf_tenant_id_unique');
            $table->foreign(['tenant_id', 'user_id'], 'ntf_user_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['tenant_id', 'user_id', 'dedupe_key'], 'ntf_dedupe_unique');
            $table->index(['tenant_id', 'user_id', 'read_at', 'created_at'], 'ntf_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
