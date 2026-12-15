<?php

namespace App\Modules\Catalog\Console;

use App\Models\ReferenceDataset;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Catalog\Services\ReferenceResourceCopier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copia insumos de uma base de referência (ex.: SINAPI) para o catálogo da organização (Fase 4C). A regra está em
 * {@see ReferenceResourceCopier}; `--dry-run` executa e desfaz.
 */
class CopySinapiResourcesCommand extends Command
{
    protected $signature = 'viaobras:catalog:copy-references
        {--tenant= : ID do tenant de destino}
        {--user= : ID do usuário responsável (auditoria; precisa ser membro do tenant)}
        {--dataset= : ID da base de referência de origem (o regime define o preço da mão de obra)}
        {--kinds=material,labor : Tipos a copiar (material, labor, equipment, service)}
        {--dry-run : Executa e desfaz (nada é gravado)}';

    protected $description = 'Copia insumos de uma base de referência (SINAPI) para o catálogo de insumos da organização.';

    public function handle(ReferenceResourceCopier $copier): int
    {
        $tenant = Tenant::query()->find($this->option('tenant'));
        $dataset = ReferenceDataset::query()->with('source')->find($this->option('dataset'));
        $kinds = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('kinds')))));
        if (! $tenant || ! $dataset || $kinds === [] || array_diff($kinds, ['material', 'labor', 'equipment', 'service'])) {
            $this->error('Informe --tenant, --dataset e --kinds válidos.');

            return self::FAILURE;
        }
        $user = User::query()->find($this->option('user'));
        $member = $user && DB::table('tenant_users')->where('tenant_id', $tenant->getKey())->where('user_id', $user->getKey())->exists();
        if (! $member) {
            $this->error('Informe --user de um membro do tenant.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $summary = $copier->copy($tenant, $dataset, $kinds, $user, $dry);
        if ($dry) {
            $this->warn('--dry-run: nada foi gravado.');
        }

        $this->info('Origem: '.ReferenceResourceCopier::label($dataset));
        $this->table(['Lidos', 'Criados', 'Ignorados (já existem)', 'Nome abreviado'], [[$summary['total'], $summary['created'], $summary['skip'], $summary['abbreviated']]]);
        $this->line('Por tipo: '.json_encode($summary['by_kind']));
        $this->line('Unidades criadas: '.($summary['units_created'] ? implode(', ', $summary['units_created']) : 'nenhuma'));

        return self::SUCCESS;
    }
}
