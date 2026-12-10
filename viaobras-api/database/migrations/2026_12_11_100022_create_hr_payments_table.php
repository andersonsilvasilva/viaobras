<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** RH: pagamentos de pessoal de uma competência. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_payments', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->date('paid_on');
            $table->date('competence'); // sempre o dia 1 do mês
            $table->string('type', 30);
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'hrpay_tenant_id_unique');
            $table->foreign('created_by', 'hrpay_created_fk')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('approved_by', 'hrpay_approved_fk')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'competence'], 'hrpay_competence_idx');
        });
        DB::statement("ALTER TABLE hr_payments ADD CONSTRAINT chk_hrpay_status CHECK (status IN ('pending','finalized','canceled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_payments');
    }
};
