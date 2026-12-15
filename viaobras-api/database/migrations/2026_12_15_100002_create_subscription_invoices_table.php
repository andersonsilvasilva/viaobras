<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Cobranças da assinatura: implantação (sequência 0) e mensalidades/anuidades (1, 2, 3…). Cancelar não apaga. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('organization_id')->constrained('tenants')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedSmallInteger('sequence');
            $table->string('kind', 10);
            $table->string('description', 200);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('due_on');
            $table->decimal('amount', 12, 2);
            $table->string('status', 12)->default('pending');
            $table->date('paid_on')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamps();

            // a mesma cobrança nunca é emitida duas vezes (emissão automática e manual juntas)
            $table->unique(['subscription_id', 'sequence'], 'sinv_subscription_sequence_unique');
            $table->index(['status', 'due_on'], 'sinv_status_due_index');
        });

        DB::statement("ALTER TABLE subscription_invoices ADD CONSTRAINT chk_sinv_kind CHECK (kind IN ('setup','recurring'))");
        DB::statement("ALTER TABLE subscription_invoices ADD CONSTRAINT chk_sinv_status CHECK (status IN ('pending','paid','cancelled'))");
        DB::statement('ALTER TABLE subscription_invoices ADD CONSTRAINT chk_sinv_amount CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
    }
};
