<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Assinatura cancelada pode sair da lista (exclusão lógica): cobranças e baixas ficam no banco, como histórico financeiro. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->string('delete_reason', 300)->nullable()->after('deleted_by');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn(['delete_reason', 'deleted_at']);
        });
    }
};
