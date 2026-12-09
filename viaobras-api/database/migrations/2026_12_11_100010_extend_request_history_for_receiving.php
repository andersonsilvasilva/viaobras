<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration de AJUSTE (7C): o histórico da solicitação ganha a ação `unreceive` (estorno de recebimento tira a
 * solicitação de "atendida" e a devolve a "com pedido"). O down() falha, de propósito, se já houver essa ação.
 */
return new class extends Migration
{
    private const OLD = "'submit','approve','send_back','reject','revoke_approval','fulfill','revert_fulfillment','cancel','open_quotation','cancel_quotation','order','cancel_order'";

    public function up(): void
    {
        $this->apply(self::OLD.",'unreceive'");
    }

    public function down(): void
    {
        $this->apply(self::OLD);
    }

    private function apply(string $actions): void
    {
        DB::statement('ALTER TABLE purchase_request_history DROP CHECK chk_preqh_action');
        DB::statement("ALTER TABLE purchase_request_history ADD CONSTRAINT chk_preqh_action CHECK (action IN ({$actions}))");
    }
};
