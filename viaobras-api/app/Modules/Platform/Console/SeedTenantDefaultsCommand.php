<?php

namespace App\Modules\Platform\Console;

use App\Models\Tenant;
use App\Modules\Platform\Services\TenantDefaults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Carga dos dados básicos (unidades, categorias financeiras, EPIs, motivos de ausência e SINAPI) numa organização que já existe. */
class SeedTenantDefaultsCommand extends Command
{
    protected $signature = 'viaobras:tenant:seed-defaults {slug : slug da organização} {--no-references : não copiar o catálogo SINAPI}';

    protected $description = 'Acrescenta à organização os dados básicos que faltam (nada existente é alterado).';

    public function handle(TenantDefaults $defaults): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('slug'))->first();
        if (! $tenant) {
            $this->error('Organização não encontrada.');

            return self::FAILURE;
        }

        $lists = DB::transaction(fn () => $defaults->applyLists($tenant));
        $this->info("Unidades acrescentadas: {$lists['units']}; categorias: {$lists['categories']}; EPIs: {$lists['epis']}; motivos de ausência: {$lists['absence_reasons']}; cargos: {$lists['job_titles']}.");

        if ($this->option('no-references')) {
            return self::SUCCESS;
        }

        $references = $defaults->applyReferences($tenant);
        $this->info($references === null
            ? 'SINAPI: nenhuma base de referência carregada neste servidor; nada copiado.'
            : "SINAPI ({$references['dataset']}): {$references['created']} insumos copiados, {$references['skip']} já existiam.");

        return self::SUCCESS;
    }
}
