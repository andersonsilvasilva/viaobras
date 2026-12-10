<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RH → Documentos: itens de uma pasta, com descrição e validade. Os arquivos ficam em Documentos, ligados pelo tipo
 * `hr_folder_file`. O down() falha, de propósito, se já houver arquivos ligados.
 */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement','purchase_order','goods_receipt','employee_document','employee_attendance'";

    public function up(): void
    {
        Schema::create('hr_folder_files', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('folder_id');
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->date('expires_at')->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'hrfile_tenant_id_unique');
            RS::ownerFk($table, 'folder_id', 'hr_folders', 'hrfile_folder_fk');
        });

        $this->check(self::BASE.",'hr_folder_file'");
    }

    public function down(): void
    {
        $this->check(self::BASE);
        Schema::dropIfExists('hr_folder_files');
    }

    private function check(string $types): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ({$types}))");
    }
};
