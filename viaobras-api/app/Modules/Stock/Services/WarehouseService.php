<?php

namespace App\Modules\Stock\Services;

use App\Models\Project;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Depósitos (Fase 7C, D-P162): o da obra nasce sozinho, na primeira vez que precisa (recebimento); os extras são da
 * empresa e podem apontar uma obra. Não se exclui: inativa (um inativo não recebe nem movimenta).
 */
final class WarehouseService
{
    public function __construct(private readonly RegistryService $registry) {}

    /** O depósito automático da obra ("Almoxarifado — obra"), criado se ainda não existir. */
    public function forProject(Project $project, User $actor): Warehouse
    {
        return DB::transaction(function () use ($project, $actor) {
            $existing = Warehouse::query()->where('default_for_project_id', $project->id)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            $warehouse = new Warehouse;
            $warehouse->forceFill(['company_id' => $project->company_id, 'project_id' => $project->id, 'default_for_project_id' => $project->id]);

            return $this->registry->create($warehouse, ['code' => $this->nextCode(), 'name' => 'Almoxarifado — '.$project->name], $actor);
        });
    }

    /** Depósito extra (da empresa, com ou sem obra). */
    public function create(int $companyId, ?Project $project, string $name, User $actor): Warehouse
    {
        if ($project !== null && (int) $project->company_id !== $companyId) {
            throw new DomainRuleException('A obra escolhida não é da empresa do depósito.');
        }

        return DB::transaction(function () use ($companyId, $project, $name, $actor) {
            $warehouse = new Warehouse;
            $warehouse->forceFill(['company_id' => $companyId, 'project_id' => $project?->id]);

            return $this->registry->create($warehouse, ['code' => $this->nextCode(), 'name' => trim($name)], $actor);
        });
    }

    /** @param  array{name?: string, status?: string}  $data */
    public function update(Warehouse $warehouse, array $data, User $actor): Warehouse
    {
        return $this->registry->update($warehouse, array_intersect_key($data, array_flip(['name', 'status'])), $actor);
    }

    private function nextCode(): string
    {
        $n = Warehouse::query()->count() + 1;
        while (Warehouse::query()->where('code', sprintf('ALM-%03d', $n))->exists()) {
            $n++;
        }

        return sprintf('ALM-%03d', $n);
    }
}
