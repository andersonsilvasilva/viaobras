<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** RH no Financeiro: a conta a pagar pode ser para um fornecedor OU para um funcionário (vinda de um pagamento do RH). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts_payable', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable()->change();
            $table->unsignedBigInteger('employee_id')->nullable()->after('supplier_id');
            $table->unsignedBigInteger('hr_payment_id')->nullable()->after('employee_id');
            RS::ownerFk($table, 'employee_id', 'employees', 'apay_employee_fk');
            RS::ownerFk($table, 'hr_payment_id', 'hr_payments', 'apay_hr_payment_fk');
        });

        DB::statement('ALTER TABLE accounts_payable ADD CONSTRAINT chk_apay_payee CHECK ((supplier_id IS NULL) <> (employee_id IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE accounts_payable DROP CHECK chk_apay_payee');
        // o MySQL não muda a nulidade de coluna presa a uma chave estrangeira: solta e recria a do fornecedor
        Schema::table('accounts_payable', function (Blueprint $table) {
            $table->dropForeign('apay_employee_fk');
            $table->dropForeign('apay_hr_payment_fk');
            $table->dropForeign('apay_party_fk');
        });
        Schema::table('accounts_payable', function (Blueprint $table) {
            $table->dropIndex('apay_employee_fk');
            $table->dropIndex('apay_hr_payment_fk');
            $table->dropColumn(['employee_id', 'hr_payment_id']);
        });
        Schema::table('accounts_payable', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable(false)->change();
            RS::ownerFk($table, 'supplier_id', 'suppliers', 'apay_party_fk');
        });
    }
};
