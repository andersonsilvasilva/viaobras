<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration de AJUSTE (7B): a solicitação ganha as situações `quoting` (cotação aberta) e `ordered` (com pedido) e o
 * histórico, as ações que levam a elas. O down() volta aos CHECKs anteriores e falha, de propósito, se já houver
 * solicitação nessas situações.
 */
return new class extends Migration
{
    private const OLD_STATES = "'draft','pending','approved','rejected','received','canceled'";

    private const NEW_STATES = "'draft','pending','approved','quoting','ordered','rejected','received','canceled'";

    private const OLD_ACTIONS = "'submit','approve','send_back','reject','revoke_approval','fulfill','revert_fulfillment','cancel'";

    private const NEW_ACTIONS = "'submit','approve','send_back','reject','revoke_approval','fulfill','revert_fulfillment','cancel','open_quotation','cancel_quotation','order','cancel_order'";

    public function up(): void
    {
        $this->apply(self::NEW_STATES, self::NEW_ACTIONS, "'approved','quoting','ordered','rejected','received'");
    }

    public function down(): void
    {
        $this->apply(self::OLD_STATES, self::OLD_ACTIONS, "'approved','rejected','received'");
    }

    private function apply(string $states, string $actions, string $decided): void
    {
        foreach (['chk_preq_status', 'chk_preq_decision'] as $check) {
            DB::statement("ALTER TABLE purchase_requests DROP CHECK {$check}");
        }
        DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT chk_preq_status CHECK (status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT chk_preq_decision CHECK (
            (status IN ('draft','pending') AND decided_by IS NULL AND decided_at IS NULL)
            OR (status IN ({$decided}) AND decided_by IS NOT NULL AND decided_at IS NOT NULL)
            OR status = 'canceled')");

        foreach (['chk_preqh_to', 'chk_preqh_from', 'chk_preqh_action'] as $check) {
            DB::statement("ALTER TABLE purchase_request_history DROP CHECK {$check}");
        }
        DB::statement("ALTER TABLE purchase_request_history ADD CONSTRAINT chk_preqh_to CHECK (to_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_request_history ADD CONSTRAINT chk_preqh_from CHECK (from_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_request_history ADD CONSTRAINT chk_preqh_action CHECK (action IN ({$actions}))");
    }
};
