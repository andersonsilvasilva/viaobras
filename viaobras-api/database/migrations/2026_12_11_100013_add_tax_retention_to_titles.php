<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Impostos do lançamento: `taxes` guarda os % informados e se cada um é retido; `retention_total` é a soma dos retidos
| (calculada pelo servidor sobre o valor bruto). O que falta pagar/receber desconta a retenção.
*/
return new class extends Migration
{
    private const TABLES = ['accounts_payable' => 'apay', 'accounts_receivable' => 'arec'];

    public function up(): void
    {
        foreach (self::TABLES as $table => $prefix) {
            Schema::table($table, function (Blueprint $t): void {
                $t->json('taxes')->nullable()->after('discount');
                $t->decimal('retention_total', 15, 2)->default(0)->after('taxes');
            });
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT chk_{$prefix}_retention CHECK (retention_total >= 0 AND retention_total <= amount)");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $prefix) {
            DB::statement("ALTER TABLE {$table} DROP CHECK chk_{$prefix}_retention");
            Schema::table($table, function (Blueprint $t): void {
                $t->dropColumn(['taxes', 'retention_total']);
            });
        }
    }
};
