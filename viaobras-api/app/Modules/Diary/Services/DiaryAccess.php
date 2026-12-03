<?php

namespace App\Modules\Diary\Services;

use App\Models\ConstructionDiary;
use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem pode o quê no RDO (FASE6C_MODELO.md §2 e §5): permissão do módulo E acesso por obra (D-P24). Ver exige
 * `diary.view` e ver a obra; qualquer escrita exige também nível `edit` na obra.
 *  - criar, editar, excluir, fotos e enviar: `diary.manage` (qualquer pessoa, não só quem criou — D-P141);
 *  - aprovar e devolver: `diary.approve`.
 * RDO que o usuário não pode ver → 404. As checagens passam por $user->can(), que respeita o token (D-29).
 */
final class DiaryAccess
{
    public function __construct(private readonly ProjectAccess $projects) {}

    public function canView(User $user, Project $project): bool
    {
        return $user->can('diary.view') && $this->projects->allows($user, $project, 'view');
    }

    public function canManage(User $user, Project $project): bool
    {
        return $user->can('diary.manage') && $this->projects->allows($user, $project, 'edit');
    }

    public function canRun(User $user, Project $project, string $action): bool
    {
        return $action === 'submit'
            ? $this->canManage($user, $project)
            : $user->can('diary.approve') && $this->projects->allows($user, $project, 'edit');
    }

    /**
     * O que mostrar na tela: o que a situação permite E o usuário pode fazer (a API confere de novo).
     *
     * @return array{edit: bool, delete: bool, actions: list<string>}
     */
    public function abilities(User $user, ConstructionDiary $diary, Project $project): array
    {
        $manage = $this->canManage($user, $project) && $diary->isDraft();
        $closed = in_array($project->status, ['completed', 'canceled'], true);

        return [
            'edit' => $manage,
            'delete' => $manage && $diary->submitted_at === null,
            'actions' => array_values(array_filter(
                ConstructionDiaryWorkflow::actionsFrom($diary->status),
                fn (string $action) => (! $closed || $action === 'send_back') && $this->canRun($user, $project, $action),
            )),
        ];
    }

    /** Restringe a consulta aos RDOs visíveis. */
    public function visible(Builder $query, User $user): Builder
    {
        if (! $user->can('diary.view')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('construction_diaries.project_id', $this->projects->visible(Project::query(), $user)->select('projects.id'));
    }

    /** Quantos RDOs enviados esperam a aprovação deste usuário. */
    public function awaitingApproval(User $user): int
    {
        if (! $user->can('diary.approve')) {
            return 0;
        }
        $byProject = $this->visible(ConstructionDiary::query(), $user)->where('status', 'submitted')
            ->selectRaw('project_id, count(*) as total')->groupBy('project_id')->pluck('total', 'project_id');

        return (int) Project::query()->whereIn('id', $byProject->keys())->get()
            ->filter(fn (Project $project) => $this->projects->allows($user, $project, 'edit'))
            ->sum(fn (Project $project) => $byProject[$project->id]);
    }
}
