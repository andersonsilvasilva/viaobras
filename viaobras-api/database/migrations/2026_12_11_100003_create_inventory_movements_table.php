<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Movimentações de estoque (Fase 7C): SÓ INCLUSÃO. O saldo é a soma delas (D-10). Transferência = duas (saída e entrada, a entrada aponta a saída); estorno = movimentação que desfaz outra (`reverses_id`, uma só vez). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_movements', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('warehouse_id');
            $table->string('kind', 15);
            $table->string('reference_type', 30)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('reverses_id')->nullable();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('withdrawn_by', 150)->nullable();
            $table->date('occurred_on');
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at', 6)->useCurrent();

            RS::tenantKey($table, 'invmov_tenant_id_unique');
            $table->unique(['tenant_id', 'reverses_id'], 'invmov_reverses_unique');
            RS::ownerFk($table, 'warehouse_id', 'warehouses', 'invmov_warehouse_fk');
            RS::ownerFk($table, 'reverses_id', 'inventory_movements', 'invmov_reverses_fk');
            RS::ownerFk($table, 'project_id', 'projects', 'invmov_project_fk');
            $table->foreign(['tenant_id', 'created_by'], 'invmov_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'warehouse_id', 'occurred_on'], 'invmov_wh_idx');
            $table->index(['tenant_id', 'reference_type', 'reference_id'], 'invmov_ref_idx');
        });

        DB::statement("ALTER TABLE inventory_movements ADD CONSTRAINT chk_invmov_kind CHECK (kind IN ('receipt','issue','transfer_in','transfer_out','adjustment','reversal'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
