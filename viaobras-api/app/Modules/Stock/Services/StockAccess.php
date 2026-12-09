<?php

namespace App\Modules\Stock\Services;

use App\Models\Project;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Projects\Services\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem pode o quê no estoque (FASE7C_MODELO.md D-P170): permissão E, quando o depósito é de uma obra, acesso a ela.
 *  - ver saldos e movimentações: `stock.view` (depósito de obra: ver a obra);
 *  - saída, transferência, pedir ajuste e criar/editar depósito: `stock.manage` (depósito de obra: nível `edit`);
 *  - aprovar ajuste: `stock.adjust` (e poder movimentar o depósito).
 * Depósito da empresa (sem obra) exige só a permissão. Depósito invisível → 404.
 */
final class StockAccess
{
    public function __construct(private readonly ProjectAccess $projects) {}

    public function canView(User $user, Warehouse $warehouse): bool
    {
        return $user->can('stock.view') && $this->onProject($user, $warehouse->project_id, 'view');
    }

    public function canManage(User $user, Warehouse $warehouse): bool
    {
        return $user->can('stock.manage') && $this->onProject($user, $warehouse->project_id, 'edit');
    }

    public function canDecide(User $user, Warehouse $warehouse): bool
    {
        return $user->can('stock.adjust') && $this->onProject($user, $warehouse->project_id, 'edit');
    }

    /** Depósitos que o usuário vê. */
    public function visible(Builder $query, User $user): Builder
    {
        if (! $user->can('stock.view')) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->can('projects.manage')) {
            return $query;
        }
        $column = $query->getModel()->getTable().'.project_id';

        return $query->where(fn (Builder $w) => $w->whereNull($column)
            ->orWhereIn($column, $this->projects->visible(Project::query(), $user)->select('projects.id')));
    }

    /** @return array{manage: bool, adjust: bool} */
    public function abilities(User $user, Warehouse $warehouse): array
    {
        return ['manage' => $this->canManage($user, $warehouse), 'adjust' => $this->canDecide($user, $warehouse)];
    }

    private function onProject(User $user, ?int $projectId, string $level): bool
    {
        if ($projectId === null) {
            return true;
        }
        $project = Project::query()->find($projectId);

        return $project !== null && $this->projects->allows($user, $project, $level);
    }
}
