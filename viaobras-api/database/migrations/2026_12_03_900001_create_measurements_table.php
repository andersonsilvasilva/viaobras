<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Medições do contrato (Fase 5B, D-P51 a D-P56). Sem exclusão: só status. Valores podem ser negativos (correção, D-P53). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurements', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('contract_id');
            $table->unsignedInteger('number');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('gross_value', 15, 2)->default(0);
            $table->decimal('retention_percent', 7, 4)->default(0);
            $table->decimal('retention_value', 15, 2)->default(0);
            $table->decimal('net_value', 15, 2)->default(0);
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('payable_id')->nullable();
            $table->unsignedBigInteger('receivable_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            RS::tenantKey($table, 'msr_tenant_id_unique');
            $table->unique(['tenant_id', 'contract_id', 'id'], 'msr_contract_id_unique'); // alvo da FK dos itens
            $table->unique(['tenant_id', 'contract_id', 'number'], 'msr_number_unique');
            RS::ownerFk($table, 'contract_id', 'contracts', 'msr_contract_fk');
            RS::ownerFk($table, 'payable_id', 'accounts_payable', 'msr_payable_fk');
            RS::ownerFk($table, 'receivable_id', 'accounts_receivable', 'msr_receivable_fk');
            $table->foreign(['tenant_id', 'submitted_by'], 'msr_submitter_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'created_by'], 'msr_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'status'], 'msr_status_idx');
        });

        DB::statement("ALTER TABLE measurements ADD CONSTRAINT chk_msr_status CHECK (status IN ('draft','submitted','approved','rejected','canceled'))");
        DB::statement('ALTER TABLE measurements ADD CONSTRAINT chk_msr_period CHECK (period_end >= period_start)');
        DB::statement('ALTER TABLE measurements ADD CONSTRAINT chk_msr_retention CHECK (retention_percent >= 0 AND retention_percent < 100)');
        DB::statement('ALTER TABLE measurements ADD CONSTRAINT chk_msr_net CHECK (net_value = gross_value - retention_value)');
        // no máximo um título, e só de medição aprovada
        DB::statement("ALTER TABLE measurements ADD CONSTRAINT chk_msr_title CHECK ((payable_id IS NULL OR receivable_id IS NULL)
            AND (status = 'approved' OR (payable_id IS NULL AND receivable_id IS NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('measurements');
    }
};
