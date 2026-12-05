<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plano contratado e seus limites (ONBOARDING_MODELO.md). Os limites ficam gravados na organização: mudar a tabela de
 * preços não altera quem já contratou. NULL = sem limite (organizações anteriores continuam assim).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('plan', 20)->nullable()->after('status');
            $table->unsignedInteger('max_users')->nullable()->after('plan');
            $table->unsignedInteger('max_active_projects')->nullable()->after('max_users');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['plan', 'max_users', 'max_active_projects']);
        });
    }
};
