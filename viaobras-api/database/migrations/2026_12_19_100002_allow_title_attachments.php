<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 8B: documentos (boleto, nota, comprovante) podem ser ligados a contas a pagar e a receber. O down() falha se já houver anexos. */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement','purchase_order','goods_receipt','employee_document','employee_attendance','hr_folder_file'";

    public function up(): void
    {
        $this->check(self::BASE.",'account_payable','account_receivable'");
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
