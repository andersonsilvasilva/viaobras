<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Contas bancárias e chaves PIX de recebimento de fornecedores e clientes (lista guardada no próprio cadastro). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['suppliers', 'customers'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->json('bank_accounts')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['suppliers', 'customers'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropColumn('bank_accounts');
            });
        }
    }
};
