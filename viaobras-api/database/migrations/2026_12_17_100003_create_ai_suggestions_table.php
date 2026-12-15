<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sugestões da IA aguardando revisão humana (nunca aplicadas sozinhas): a descrição digitada, a proposta já
 * validada pelo servidor e quem aprovou. Fica ligada à obra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_suggestions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->string('feature', 40);
            $table->text('prompt');
            $table->json('payload');
            $table->string('model', 60);
            $table->string('status', 10)->default('proposed');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'feature', 'status'], 'aisug_project_idx');
        });

        DB::statement("ALTER TABLE ai_suggestions ADD CONSTRAINT chk_aisug_status CHECK (status IN ('proposed','applied','discarded'))");
        DB::statement("ALTER TABLE ai_suggestions ADD CONSTRAINT chk_aisug_review CHECK (status <> 'applied' OR reviewed_by IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_suggestions');
    }
};
