<?php

use App\Modules\Registry\Database\RegistrySchema as RS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Etapa do lançamento: da obra (etapa do orçamento) ou do planejamento (atividade). No máximo uma, pela aplicação. */
return new class extends Migration
{
    private const TABLES = ['accounts_payable' => 'apay', 'accounts_receivable' => 'arec'];

    public function up(): void
    {
        foreach (self::TABLES as $name => $prefix) {
            Schema::table($name, function (Blueprint $table) use ($prefix) {
                $table->unsignedBigInteger('budget_group_id')->nullable();
                $table->unsignedBigInteger('schedule_task_id')->nullable();
                RS::ownerFk($table, 'budget_group_id', 'budget_groups', "{$prefix}_group_fk");
                RS::ownerFk($table, 'schedule_task_id', 'schedule_tasks', "{$prefix}_task_fk");
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name => $prefix) {
            Schema::table($name, function (Blueprint $table) use ($prefix) {
                foreach (["{$prefix}_group_fk", "{$prefix}_task_fk"] as $key) {
                    $table->dropForeign($key);
                    $table->dropIndex($key);
                }
                $table->dropColumn(['budget_group_id', 'schedule_task_id']);
            });
        }
    }
};
