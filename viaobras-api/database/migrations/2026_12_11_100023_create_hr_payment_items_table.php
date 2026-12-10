<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** RH: quanto cada funcionário recebe num pagamento. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_payment_items', function (Blueprint $table) {
            RS::base($table);
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('employee_id');
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            RS::tenantKey($table, 'hrpayitem_tenant_id_unique');
            RS::ownerFk($table, 'payment_id', 'hr_payments', 'hrpayitem_payment_fk');
            RS::ownerFk($table, 'employee_id', 'employees', 'hrpayitem_employee_fk');
            $table->unique(['tenant_id', 'payment_id', 'employee_id'], 'hrpayitem_employee_unique');
        });
        DB::statement('ALTER TABLE hr_payment_items ADD CONSTRAINT chk_hrpayitem_amount CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_payment_items');
    }
};
