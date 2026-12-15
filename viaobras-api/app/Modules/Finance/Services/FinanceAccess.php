<?php

namespace App\Modules\Finance\Services;

use App\Models\Project;
use App\Models\User;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Projects\Services\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem pode o quê no Financeiro (D-F02/D-F03). Permissões: `finance.view`, `finance.manage`, `finance.pay`.
 *  - título COM obra segue o acesso por obra (D-P24): ver exige `view` na obra, alterar e baixar exigem `edit`;
 *  - título sem obra exige só a permissão;
 *  - saldos, extrato e fluxo de caixa são da organização inteira: exigem também ver todas as obras.
 * Título que a pessoa não pode ver → 404.
 */
final class FinanceAccess
{
    public function __construct(private readonly ProjectAccess $projects) {}

    /** Financeiro de todas as obras: quem edita todas as obras (`projects.manage`) ou tem `finance.all` (papel Financeiro). */
    public function allProjects(User $user): bool
    {
        return $user->can('projects.manage') || $user->can('finance.all');
    }

    /** Obras que a pessoa pode escolher e ver nos relatórios do Financeiro. */
    public function projectsFor(User $user): Builder
    {
        return $this->allProjects($user) ? Project::query() : $this->projects->visible(Project::query(), $user);
    }

    public function seesWholeOrganization(User $user): bool
    {
        return $user->can('finance.view') && $this->allProjects($user);
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function visible(Builder $query, User $user): Builder
    {
        if (! $user->can('finance.view')) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->allProjects($user)) {
            return $query;
        }
        $column = $query->getModel()->getTable().'.project_id';

        return $query->where(fn (Builder $w) => $w->whereNull($column)
            ->orWhereIn($column, $this->projects->visible(Project::query(), $user)->select('projects.id')));
    }

    public function canView(User $user, AccountTitle $title): bool
    {
        return $user->can('finance.view') && ($this->allProjects($user) || $this->onProject($user, $title->project_id, 'view'));
    }

    /** Lançar, editar e cancelar (`finance.manage`) ou baixar e estornar (`finance.pay`) num título desta obra. */
    public function canAct(User $user, string $permission, ?int $projectId): bool
    {
        return $user->can('finance.view') && $user->can($permission) && ($this->allProjects($user) || $this->onProject($user, $projectId, 'edit'));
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
