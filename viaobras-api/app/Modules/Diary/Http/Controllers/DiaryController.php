<?php

namespace App\Modules\Diary\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ConstructionDiary;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\Project;
use App\Modules\Diary\Http\Requests\DiaryRequest;
use App\Modules\Diary\Http\Resources\DiaryResource;
use App\Modules\Diary\Services\ConstructionDiaryService;
use App\Modules\Diary\Services\ConstructionDiaryWorkflow;
use App\Modules\Diary\Services\DiaryAbsences;
use App\Modules\Diary\Services\DiaryAccess;
use App\Modules\Diary\Services\DiaryFormOptions;
use App\Modules\Diary\Services\DiaryPhotos;
use App\Modules\Registry\Http\Controllers\Concerns\ListsRecords;
use App\Modules\Registry\Services\DocumentStorage;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * RDO (Fase 6C). Autorização em duas camadas: `diary.view` na rota e DiaryAccess por obra (permissão da ação + acesso
 * à obra). Obra ou RDO invisível → 404.
 */
class DiaryController extends Controller
{
    use ListsRecords;

    private const LIST_RELATIONS = ['project', 'author', 'approver'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'labor.employee', 'absences.employee', 'equipment.equipmentRecord', 'activities.task',
        'materials.resource', 'materials.supplier', 'materials.requestItem.request', 'occurrences', 'visits', 'history.changer'];

    public function __construct(
        private readonly ConstructionDiaryService $diaries,
        private readonly ConstructionDiaryWorkflow $workflow,
        private readonly DiaryAccess $access,
        private readonly DiaryPhotos $photos,
        private readonly DiaryAbsences $absences,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'project_uuid' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:'.implode(',', ConstructionDiary::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = $this->access->visible(ConstructionDiary::query()->with(self::LIST_RELATIONS)
            ->selectSub(DocumentLink::query()->selectRaw('count(*)')->where('linkable_type', 'construction_diary')
                ->whereColumn('linkable_id', 'construction_diaries.id'), 'photos_count')
            ->addSelect('construction_diaries.*'), $request->user())
            ->orderByDesc('diary_date')->orderByDesc('id');

        if (! empty($filters['project_uuid'])) {
            $this->ofProject($query, $filters['project_uuid']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('diary_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('diary_date', '<=', $filters['to']);
        }

        return $this->paginated($query, $request, DiaryResource::class);
    }

    public function summary(Request $request): JsonResponse
    {
        $uuid = $request->validate(['project_uuid' => ['nullable', 'uuid']])['project_uuid'] ?? null;
        $base = function () use ($request, $uuid): Builder {
            $query = $this->access->visible(ConstructionDiary::query(), $request->user());
            if ($uuid !== null) {
                $this->ofProject($query, $uuid);
            }

            return $query;
        };

        return response()->json(['data' => [
            'total' => $base()->count(),
            'drafts' => $base()->where('status', 'draft')->count(),
            'submitted' => $base()->where('status', 'submitted')->count(),
            'awaiting_my_approval' => $this->access->awaitingApproval($request->user()),
        ]]);
    }

    public function options(Request $request, DiaryFormOptions $options): JsonResponse
    {
        $data = $request->validate(['project_uuid' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d']]);
        $project = $this->manageableProject($request, Project::query()->where('uuid', $data['project_uuid'])->firstOrFail());

        return response()->json(['data' => $options->for($project, $data['date'], $request->user())]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $uuid));
    }

    public function store(DiaryRequest $request): JsonResponse
    {
        $data = $request->payload();
        $project = $this->manageableProject($request, Project::query()->findOrFail($data['project_id']));
        $this->assertReferences($request, $data, null);

        return $this->respond($request, $this->diaries->create($project, $data['date'], $data, $request->user()), 201);
    }

    public function update(DiaryRequest $request, string $uuid): JsonResponse
    {
        $diary = $this->manageable($request, $uuid);
        $data = $request->payload();
        $this->assertReferences($request, $data, $diary);

        return $this->respond($request, $this->diaries->update($diary, $data, $request->user()));
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $this->diaries->delete($this->manageable($request, $uuid), $request->user());

        return response()->json(null, 204);
    }

    public function copyPrevious(Request $request, string $uuid): JsonResponse
    {
        $diary = $this->manageable($request, $uuid);
        $copied = $this->diaries->copyFromPrevious($diary, $request->user());
        $response = $this->respond($request, $diary->refresh());

        return $response->setData($response->getData(true) + ['copied' => $copied]);
    }

    /** O que a aprovação vai somar ao cronograma (D-P143). */
    public function preview(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->workflow->preview($this->find($request, $uuid))]);
    }

    public function workflow(Request $request, string $uuid, string $action): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']], attributes: ['reason' => 'motivo'])['reason'] ?? null;
        $diary = $this->find($request, $uuid);
        if (! $this->access->canRun($request->user(), $diary->project, $action)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para esta ação neste RDO.');
        }

        $result = $this->workflow->run($diary, $action, $request->user(), $reason);
        $response = $this->respond($request, $result['diary']);

        return $response->setData($response->getData(true) + ['progress' => $result['progress']]);
    }

    // ------------------------------------------------------------ fotos (D-P148)

    public function photos(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->photos->of($this->find($request, $uuid))->get()
            ->map(fn (Document $d) => $this->photo($d))->values()]);
    }

    public function storePhoto(Request $request, string $uuid): JsonResponse
    {
        $diary = $this->manageable($request, $uuid);
        $data = $request->validate(
            ['file' => ['required', 'file', 'max:'.(int) config('viaobras.documents.max_kb')], 'caption' => ['nullable', 'string', 'max:200']],
            attributes: ['file' => 'foto', 'caption' => 'legenda']);

        return response()->json(['data' => $this->photo($this->photos->add($diary, $data['file'], $data['caption'] ?? null, $request->user()))], 201);
    }

    public function photoUrl(Request $request, string $uuid, string $photo, DocumentStorage $storage): JsonResponse
    {
        $document = $this->findPhoto($this->find($request, $uuid), $photo);

        return response()->json(['data' => [
            'url' => $storage->temporaryUrl($document->currentVersion, $request->user()),
            'expires_in_minutes' => (int) config('viaobras.documents.signed_url_minutes'),
        ]]);
    }

    public function destroyPhoto(Request $request, string $uuid, string $photo): JsonResponse
    {
        $diary = $this->manageable($request, $uuid);
        $this->photos->remove($diary, $this->findPhoto($diary, $photo), $request->user());

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------ apoio

    private function ofProject(Builder $query, string $uuid): void
    {
        $query->where('construction_diaries.project_id', Project::query()->where('uuid', $uuid)->value('id') ?? 0);
    }

    private function find(Request $request, string $uuid): ConstructionDiary
    {
        $diary = ConstructionDiary::query()->with('project')->where('uuid', $uuid)->firstOrFail();
        if ($diary->project === null || ! $this->access->canView($request->user(), $diary->project)) {
            throw ApiException::notFound();
        }

        return $diary;
    }

    private function manageable(Request $request, string $uuid): ConstructionDiary
    {
        $diary = $this->find($request, $uuid);
        $this->manageableProject($request, $diary->project);

        return $diary;
    }

    private function manageableProject(Request $request, Project $project): Project
    {
        if (! $this->access->canView($request->user(), $project)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canManage($request->user(), $project)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para lançar o RDO desta obra.');
        }

        return $project;
    }

    private function findPhoto(ConstructionDiary $diary, string $uuid): Document
    {
        return $this->photos->of($diary)->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * Ligação NOVA com o catálogo exige `resources.view` e com solicitação exige `supplies.view`. O que já está no RDO
     * pode ser reenviado por quem não as tem (o diário é preenchido a várias mãos, D-P141).
     */
    private function assertReferences(Request $request, array $data, ?ConstructionDiary $diary): void
    {
        $materials = collect($data['materials'] ?? []);
        foreach (['resource_id' => ['resources.view', 'o catálogo'], 'purchase_request_item_id' => ['supplies.view', 'as solicitações']] as $field => [$permission, $label]) {
            $sent = $materials->pluck($field)->filter();
            if ($sent->isEmpty() || $request->user()->can($permission)) {
                continue;
            }
            $current = $diary?->materials()->pluck($field) ?? collect();
            if ($sent->diff($current)->isNotEmpty()) {
                throw ApiException::forbidden('forbidden', "Você não tem permissão para consultar {$label}.");
            }
        }
    }

    private function photo(Document $document): array
    {
        return [
            'uuid' => $document->uuid, 'caption' => $document->title,
            'mime_type' => $document->currentVersion?->mime_type, 'size_bytes' => $document->currentVersion?->size_bytes,
            'created_at' => $document->created_at?->toIso8601String(),
        ];
    }

    private function respond(Request $request, ConstructionDiary $diary, int $status = 200): JsonResponse
    {
        $diary = ConstructionDiary::query()->with(self::DETAIL_RELATIONS)->findOrFail($diary->id);
        $diary->setAttribute('photos_count', $this->photos->of($diary)->count());
        // no rascunho a justificativa é a que o RH tem agora; depois do envio, a copiada no RDO
        if ($diary->isDraft()) {
            $reasons = $this->absences->reasons($diary->diary_date->toDateString(), $diary->absences->pluck('employee_id'));
            foreach ($diary->absences as $absence) {
                $absence->setAttribute('reason_name', $reasons[$absence->employee_id]['name'] ?? null);
                $absence->setAttribute('absence_reason_id', $reasons[$absence->employee_id]['id'] ?? null);
            }
        }
        $project = Project::query()->with(['siteAddress', 'technicalManager', 'foreman'])->findOrFail($diary->project_id);
        $neighbor = fn (string $operator, string $order) => ConstructionDiary::query()->where('project_id', $project->id)
            ->whereDate('diary_date', $operator, $diary->diary_date->toDateString())->orderBy('diary_date', $order)->first();
        $link = fn (?ConstructionDiary $d) => $d === null ? null : ['uuid' => $d->uuid, 'number' => $d->number, 'date' => $d->diary_date->toDateString()];

        $resource = (new DiaryResource($diary))->withDetail([
            'abilities' => $this->access->abilities($request->user(), $diary, $project),
            'header' => [
                'address' => $project->siteAddress?->only(['street', 'number', 'complement', 'district', 'city', 'state', 'postal_code']),
                'technical_manager' => $project->technicalManager?->name,
                'foreman' => $project->foreman?->name,
                'start_date' => $project->start_date?->toDateString(),
                'expected_end_date' => $project->expected_end_date?->toDateString(),
            ],
            'previous' => $link($neighbor('<', 'desc')),
            'next' => $link($neighbor('>', 'asc')),
        ]);

        return response()->json(['data' => $resource->resolve($request)], $status);
    }
}
