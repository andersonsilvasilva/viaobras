<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Uso da IA por organização (limite por hora e acompanhamento de custo). Só números e o resultado: o texto digitado
 * pelo cliente e a resposta ficam na sugestão (`ai_suggestions`), nunca aqui. Nada é apagado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->string('feature', 40);
            $table->string('model', 60);
            $table->string('status', 10);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'created_at'], 'aiusage_org_idx');
            $table->index(['user_id', 'created_at'], 'aiusage_user_idx');
        });

        DB::statement("ALTER TABLE ai_usage_logs ADD CONSTRAINT chk_aiusage_status CHECK (status IN ('ok','error'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
