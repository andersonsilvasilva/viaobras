<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Decisões sobre a medição — só inserção. `totals_hash` protege o que foi aprovado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_approvals', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('measurement_id');
            $table->string('decision', 10);
            $table->string('comment', 1000)->nullable();
            $table->char('totals_hash', 64);
            $table->unsignedBigInteger('decided_by');
            $table->timestamp('decided_at', 6)->useCurrent();

            RS::tenantKey($table, 'msrap_tenant_id_unique');
            RS::ownerFk($table, 'measurement_id', 'measurements', 'msrap_measurement_fk');
            $table->foreign(['tenant_id', 'decided_by'], 'msrap_decider_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement("ALTER TABLE measurement_approvals ADD CONSTRAINT chk_msrap_decision CHECK (decision IN ('approved','rejected'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_approvals');
    }
};
