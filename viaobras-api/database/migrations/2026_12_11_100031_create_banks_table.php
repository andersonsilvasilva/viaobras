<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Instituições financeiras: tabela GLOBAL (dado público, igual para todas as organizações). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->char('code', 8)->unique(); // raiz do CNPJ
            $table->string('name', 150);
            $table->string('segment', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banks');
    }
};
