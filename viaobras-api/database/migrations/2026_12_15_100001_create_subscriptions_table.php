<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assinaturas das organizações (ASSINATURAS_DASHBOARD_MODELO.md, parte A). Tabelas da PLATAFORMA: ligam-se à
 * organização por `organization_id` e nunca guardam dados de negócio dela. Nada é excluído: cancelar muda a situação.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->string('plan', 30);
            $table->string('cycle', 10);
            $table->decimal('amount', 12, 2);
            $table->decimal('setup_fee', 12, 2)->default(0);
            $table->date('first_due_on');
            $table->unsignedTinyInteger('due_day');
            $table->string('status', 12)->default('active');
            // só uma assinatura ATIVA por organização: NULL (cancelada) não conflita no UNIQUE
            $table->unsignedBigInteger('active_organization_id')->nullable()->virtualAs("IF(status = 'active', organization_id, NULL)");
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamps();

            $table->unique('active_organization_id', 'subs_one_active_unique');
        });

        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT chk_subs_cycle CHECK (cycle IN ('monthly','annual'))");
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT chk_subs_status CHECK (status IN ('active','cancelled'))");
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT chk_subs_amounts CHECK (amount >= 0 AND setup_fee >= 0)');
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT chk_subs_due_day CHECK (due_day BETWEEN 1 AND 28)');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
