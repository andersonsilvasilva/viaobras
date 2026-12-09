<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migration de AJUSTE (7C): o pedido ganha as situações `partially_received` e `received`; o item, a quantidade
 * recebida (só o que foi aceito: ok ou avariado); o histórico, as ações `receive` e `cancel_receipt`. O down() volta
 * aos CHECKs anteriores e falha, de propósito, se já houver pedido recebido.
 */
return new class extends Migration
{
    private const OLD_STATES = "'draft','pending','approved','issued','rejected','canceled'";

    private const NEW_STATES = "'draft','pending','approved','issued','partially_received','received','rejected','canceled'";

    private const OLD_ACTIONS = "'submit','approve_level_1','approve','send_back','reject','issue','cancel'";

    private const NEW_ACTIONS = "'submit','approve_level_1','approve','send_back','reject','issue','cancel','receive','cancel_receipt'";

    public function up(): void
    {
        $this->orders(self::NEW_STATES, "'approved','issued','partially_received','received','canceled'", "'issued','partially_received','received'", 20);
        $this->history(self::NEW_STATES, self::NEW_ACTIONS, 20);
        Schema::table('purchase_order_items', function ($table) {
            $table->decimal('quantity_received', 15, 4)->default(0)->after('quantity');
        });
        DB::statement('ALTER TABLE purchase_order_items ADD CONSTRAINT chk_pordit_received CHECK (quantity_received >= 0 AND quantity_received <= quantity)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE purchase_order_items DROP CHECK chk_pordit_received');
        Schema::table('purchase_order_items', function ($table) {
            $table->dropColumn('quantity_received');
        });
        $this->history(self::OLD_STATES, self::OLD_ACTIONS, 10);
        $this->orders(self::OLD_STATES, "'approved','issued','canceled'", "'issued'", 10);
    }

    private function orders(string $states, string $payable, string $issued, int $length): void
    {
        foreach (['chk_pord_status', 'chk_pord_payable', 'chk_pord_issued'] as $check) {
            DB::statement("ALTER TABLE purchase_orders DROP CHECK {$check}");
        }
        DB::statement("ALTER TABLE purchase_orders MODIFY status VARCHAR({$length}) NOT NULL DEFAULT 'draft'");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_status CHECK (status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_payable CHECK (payable_id IS NULL OR status IN ({$payable}))");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT chk_pord_issued CHECK (status NOT IN ({$issued}) OR issued_on IS NOT NULL)");
    }

    private function history(string $states, string $actions, int $length): void
    {
        foreach (['chk_pordh_to', 'chk_pordh_from', 'chk_pordh_action'] as $check) {
            DB::statement("ALTER TABLE purchase_order_history DROP CHECK {$check}");
        }
        DB::statement("ALTER TABLE purchase_order_history MODIFY from_status VARCHAR({$length}) NOT NULL");
        DB::statement("ALTER TABLE purchase_order_history MODIFY to_status VARCHAR({$length}) NOT NULL");
        DB::statement('ALTER TABLE purchase_order_history MODIFY action VARCHAR(20) NOT NULL');
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_to CHECK (to_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_from CHECK (from_status IN ({$states}))");
        DB::statement("ALTER TABLE purchase_order_history ADD CONSTRAINT chk_pordh_action CHECK (action IN ({$actions}))");
    }
};
