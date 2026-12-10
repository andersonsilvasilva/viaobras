<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RH, controle diário: justificativa de ausência e observação de um funcionário num dia.
 * Presença não é gravada aqui: vem do diário de obra. Anexos ligam pelo tipo `employee_attendance`.
 * O down() falha, de propósito, se já houver arquivos ligados.
 */
return new class extends Migration
{
    private const BASE = "'company','company_branch','customer','supplier','employee','equipment','project','contract','contract_addendum','purchase_request','construction_diary','measurement','purchase_order','goods_receipt','employee_document'";

    public function up(): void
    {
        Schema::create('employee_attendances', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->unsignedBigInteger('absence_reason_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'empatt_tenant_id_unique');
            RS::ownerFk($table, 'employee_id', 'employees', 'empatt_employee_fk');
            RS::ownerFk($table, 'absence_reason_id', 'absence_reasons', 'empatt_reason_fk');
            $table->unique(['tenant_id', 'employee_id', 'date'], 'empatt_employee_date_unique');
        });

        $this->check(self::BASE.",'employee_attendance'");
    }

    public function down(): void
    {
        $this->check(self::BASE);
        Schema::dropIfExists('employee_attendances');
    }

    private function check(string $types): void
    {
        DB::statement('ALTER TABLE document_links DROP CHECK chk_doclink_type');
        DB::statement("ALTER TABLE document_links ADD CONSTRAINT chk_doclink_type CHECK (linkable_type IN ({$types}))");
    }
};
