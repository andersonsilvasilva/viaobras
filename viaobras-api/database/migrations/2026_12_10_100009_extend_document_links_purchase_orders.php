<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration de AJUSTE: `document_links` passa a aceitar `purchase_order` (anexos do pedido: proposta do fornecedor,
 * nota). O down() volta ao CHECK anterior e falha, de propósito, se já houver vínculos com pedido.
 */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary'";

    public function up(): void
    {
        $this->check(self::BASE.",'measurement'", true);
    }

    public function down(): void
    {
        $this->check(self::BASE.",'measurement'", false);
    }

    private function check(string $types, bool $withOrder): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        $list = $withOrder ? $types.",'purchase_order'" : $types;
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ({$list}))");
    }
};
