<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Formas de pagamento cadastráveis (8D): nome livre da organização (ex.: "PIX Sicredi", "Boleto Itaú") ligado a um dos
 * tipos fixos (pix, boleto, transfer, card, cash, check). O tipo continua em `financial_transactions.method`, então
 * filtros e relatórios não mudam; a forma escolhida fica em `payment_method_id`. Não se excluem: ficam inativas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('name', 60);
            $table->string('kind', 10);
            $table->string('status', 10)->default('active');
            $table->timestamps();

            RS::tenantKey($table, 'pm_tenant_id_unique');
            $table->unique(['tenant_id', 'name'], 'pm_name_unique');
        });

        RS::statusCheck('payment_methods');
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT chk_pm_kind CHECK (kind IN ('pix','boleto','transfer','card','cash','check'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
