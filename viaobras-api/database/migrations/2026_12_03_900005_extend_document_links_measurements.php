<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration de AJUSTE: `document_links` passa a aceitar `measurement` (anexos da medição, D-P55).
 * O down() volta ao CHECK anterior e falha, de propósito, se já houver anexos de medição.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ('company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ('company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary'))");
    }
};
