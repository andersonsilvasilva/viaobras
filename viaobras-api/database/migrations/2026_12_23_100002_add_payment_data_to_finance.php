<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 8D: a forma de pagamento escolhida na baixa (`payment_method_id`) e os dados de cobrança do título — linha digitável
 * ou código de barras do boleto (só dígitos) e chave ou "copia e cola" do PIX. A API só guarda e mostra; não emite nem
 * confere com o banco.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_method_id')->nullable()->after('method');
            RS::ownerFk($table, 'payment_method_id', 'payment_methods', 'ftx_payment_method_fk');
        });

        foreach (['accounts_payable', 'accounts_receivable'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('boleto_line', 48)->nullable();
                $table->string('pix_code', 600)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['accounts_payable', 'accounts_receivable'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['boleto_line', 'pix_code']));
        }

        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropForeign('ftx_payment_method_fk');
            $table->dropColumn('payment_method_id');
        });
    }
};
