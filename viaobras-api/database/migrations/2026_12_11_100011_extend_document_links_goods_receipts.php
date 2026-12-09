<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration de AJUSTE: `document_links` passa a aceitar `goods_receipt` (nota fiscal e fotos do recebimento, D-P172).
 * O down() volta ao CHECK anterior e falha, de propósito, se já houver vínculos com recebimento.
 */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement','purchase_order'";

    public function up(): void
    {
        $this->check(self::BASE.",'goods_receipt'");
    }

    public function down(): void
    {
        $this->check(self::BASE);
    }

    private function check(string $types): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ({$types}))");
    }
};
