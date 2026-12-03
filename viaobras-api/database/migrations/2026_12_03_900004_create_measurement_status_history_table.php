<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Histórico de status da medição — só inserção. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_status_history', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('measurement_id');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedBigInteger('changed_by');
            $table->string('reason', 1000)->nullable();
            $table->timestamp('changed_at', 6)->useCurrent();

            RS::tenantKey($table, 'msrsh_tenant_id_unique');
            RS::ownerFk($table, 'measurement_id', 'measurements', 'msrsh_measurement_fk');
            $table->foreign(['tenant_id', 'changed_by'], 'msrsh_changer_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'measurement_id', 'changed_at'], 'msrsh_measurement_idx');
        });

        DB::statement("ALTER TABLE measurement_status_history ADD CONSTRAINT chk_msrsh_to CHECK (to_status IN ('draft','submitted','approved','rejected','canceled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_status_history');
    }
};
