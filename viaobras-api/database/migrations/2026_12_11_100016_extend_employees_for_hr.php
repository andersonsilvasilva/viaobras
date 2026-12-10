<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| RH: dados complementares do funcionário (identidade, nascimento, sexo, avaliação, adiantamento) e dados salariais e
| bancários (salário base, benefícios/encargos, diária, hora extra, conta e PIX). Os salariais e bancários só são lidos
| e gravados por quem tem permissão do RH (hr.*).
*/
return new class extends Migration
{
    private const COLUMNS = ['rg', 'birth_date', 'gender', 'rating', 'receives_advance', 'base_salary', 'additional_cost',
        'daily_rate', 'overtime_rate', 'bank_name', 'bank_agency', 'bank_account', 'pix_type', 'pix_key', 'admission_status', 'documentation_status'];

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('rg', 20)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender', 10)->nullable();
            $table->string('rating', 10)->nullable();
            $table->boolean('receives_advance')->default(false);
            $table->decimal('base_salary', 15, 2)->nullable();
            $table->decimal('additional_cost', 15, 2)->nullable();
            $table->decimal('daily_rate', 15, 2)->nullable();
            $table->decimal('overtime_rate', 15, 2)->nullable();
            $table->string('bank_name', 80)->nullable();
            $table->string('bank_agency', 20)->nullable();
            $table->string('bank_account', 30)->nullable();
            $table->string('pix_type', 10)->nullable();
            $table->string('pix_key', 140)->nullable();
            $table->string('admission_status', 15)->default('pending');
            $table->string('documentation_status', 10)->default('pending');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
