<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O convite do primeiro administrador parte da PLATAFORMA, que não é membro da organização: `invited_by` NULL.
 * Quem convidou fica na auditoria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('invited_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        // convites da plataforma impedem a volta: remova-os antes. O MySQL só devolve o NOT NULL sem a chave estrangeira.
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->dropForeign('fk_ui_inviter');
        });
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('invited_by')->nullable(false)->change();
            $table->foreign(['tenant_id', 'invited_by'], 'fk_ui_inviter')->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
        });
    }
};
