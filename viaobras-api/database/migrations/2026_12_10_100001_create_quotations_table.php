<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cotações (Fase 7B, FASE7B_MODELO.md): pertencem a uma solicitação APROVADA. Código COT-NNN/AAAA por tenant e ano.
 * Não há exclusão: a cotação é cancelada (com motivo) e a solicitação volta a "aprovada". A situação só muda pelo
 * QuotationService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            RS::base($table);
            $table->uuid('uuid')->unique();
            $table->string('code', 30);
            $table->unsignedBigInteger('request_id');
            $table->string('status', 10)->default('open');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('closed_at')->nullable();
            $table->string('cancel_reason', 1000)->nullable();
            $table->timestamps();

            RS::tenantKey($table, 'quo_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'quo_code_unique');
            RS::ownerFk($table, 'request_id', 'purchase_requests', 'quo_request_fk');
            $table->foreign(['tenant_id', 'created_by'], 'quo_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['tenant_id', 'request_id', 'status'], 'quo_request_idx');
        });

        DB::statement("ALTER TABLE quotations ADD CONSTRAINT chk_quo_status CHECK (status IN ('open','closed','canceled'))");
        DB::statement("ALTER TABLE quotations ADD CONSTRAINT chk_quo_closed CHECK ((status = 'closed') = (closed_at IS NOT NULL))");
        DB::statement("ALTER TABLE quotations ADD CONSTRAINT chk_quo_canceled CHECK ((status = 'canceled') = (cancel_reason IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('quotations');
    }
};
