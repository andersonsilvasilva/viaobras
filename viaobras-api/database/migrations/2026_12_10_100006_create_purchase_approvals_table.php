<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aprovações do pedido por nível (D-P153/D-P154): no máximo UMA por nível. Só inclusão (o PurchaseOrderWorkflow cria;
 * ao devolver ou desfazer, as aprovações do ciclo ficam no histórico e a tabela do pedido é limpa pela aplicação
 * apenas ao reenviar — por isso a aprovação guarda o ciclo em que foi dada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_approvals', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('order_id');
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->unsignedTinyInteger('level');
            $table->unsignedBigInteger('decided_by');
            $table->timestamp('decided_at', 6)->useCurrent();
            $table->string('note', 1000)->nullable();

            RS::tenantKey($table, 'papr_tenant_id_unique');
            $table->unique(['tenant_id', 'order_id', 'cycle', 'level'], 'papr_unique');
            RS::ownerFk($table, 'order_id', 'purchase_orders', 'papr_order_fk');
            $table->foreign(['tenant_id', 'decided_by'], 'papr_decider_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE purchase_approvals ADD CONSTRAINT chk_papr_level CHECK (level IN (1, 2))');
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_approvals');
    }
};
