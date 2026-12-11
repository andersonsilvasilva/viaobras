<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pagamento cancelado pode ser excluído da lista; o registro fica, pelas contas canceladas ligadas a ele. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_payments', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        Schema::table('hr_payments', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
