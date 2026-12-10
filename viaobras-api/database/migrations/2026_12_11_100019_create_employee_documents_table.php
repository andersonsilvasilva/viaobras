<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RH: ficha de documentos do funcionário (RG, CPF, ASO...) com descrição, validade e "OK".
 * Os arquivos ficam em Documentos, ligados pelo tipo `employee_document`.
 * O down() falha, de propósito, se já houver arquivos ligados à ficha.
 */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement','purchase_order','goods_receipt'";

    public function up(): void
    {
        Schema::create('employee_documents', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('employee_id');
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->date('expires_at')->nullable();
            $table->boolean('checked')->default(false);
            // retirado da ficha desta pessoa (não se aplica, ex.: sem dependentes)
            $table->boolean('removed')->default(false);
            $table->timestamps();

            RS::tenantKey($table, 'empdoc_tenant_id_unique');
            RS::ownerFk($table, 'employee_id', 'employees', 'empdoc_employee_fk');
            $table->unique(['tenant_id', 'employee_id', 'name'], 'empdoc_employee_name_unique');
        });

        $this->check(self::BASE.",'employee_document'");
    }

    public function down(): void
    {
        $this->check(self::BASE);
        Schema::dropIfExists('employee_documents');
    }

    private function check(string $types): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ({$types}))");
    }
};
