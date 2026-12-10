<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->foreignId('bank_branch_id')->nullable()->after('kind')->constrained('bank_branches')->restrictOnDelete()->restrictOnUpdate();
            $table->string('account_number', 30)->nullable()->after('bank_branch_id');
        });
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_branch_id');
            $table->dropColumn('account_number');
        });
    }
};
