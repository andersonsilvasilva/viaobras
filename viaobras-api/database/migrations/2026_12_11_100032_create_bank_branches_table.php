<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Agências bancárias por UF e município: tabela GLOBAL, carregada por `viaobras:load-bank-branches`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_id')->constrained('banks')->restrictOnDelete()->restrictOnUpdate();
            $table->char('cnpj', 14)->unique();
            $table->string('code', 10)->nullable();
            $table->string('name', 100)->nullable();
            $table->char('state', 2);
            $table->string('city', 60);
            $table->string('ibge_code', 7)->nullable();
            $table->string('street', 100)->nullable();
            $table->string('number', 20)->nullable();
            $table->string('district', 60)->nullable();
            $table->string('postal_code', 8)->nullable();
            $table->string('area_code', 4)->nullable();
            $table->string('phone', 20)->nullable();

            $table->index(['state', 'city', 'bank_id'], 'branches_place_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_branches');
    }
};
