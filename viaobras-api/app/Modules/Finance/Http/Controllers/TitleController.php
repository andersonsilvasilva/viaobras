<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Project;
use App\Modules\Finance\Http\Requests\SettlementRequest;
use App\Modules\Finance\Http\Requests\TitleRequest;
use App\Modules\Finance\Http\Resources\TitleResource;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\CostCenterAllocation;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\SettlementService;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Registry\Http\Controllers\Concerns\ListsRecords;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Contas a pagar e a receber (Fase 8A). `{direction}` é `payables` ou `receivables`. Autorização em duas camadas:
 * `finance.view` na rota e FinanceAccess por título (permissão da ação + acesso por obra). Título invisível → 404.
 */
class TitleController extends Controller
{
    use ListsRecords;

    private const LIST_RELATIONS = ['party', 'company', 'project', 'category'];

    private const DETAIL_RELATIONS = [...self::LIST_RELATIONS, 'contract', 'transactions.account', 'transactions.paymentMethod', 'transactions.creator', 'transactions.reversal', 'allocations.costCenter'];

    public function __construct(
        private readonly TitleService $titles,
        private readonly SettlementService $settlements,
        private readonly FinanceAccess $access,
        private readonly CostCenterAllocation $allocations,
    ) {}

    public function index(Request $request, string $direction): JsonResponse
    {
        $query = $this->access->visible($this->model($direction)::query(), $request->user())->with($direction === 'payables' ? [...self::LIST_RELATIONS, 'employee'] : self::LIST_RELATIONS)
            ->orderBy('due_date')->orderBy('id');
        $this->filter($query, $request);

        return $this->paginated($query, $request, TitleResource::class);
    }

    public function show(Request $request, string $direction, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $direction, $uuid));
    }

    public function store(TitleRequest $request, string $direction): JsonResponse
    {
        $data = $request->payload();
        $installments = (int) ($data['installments'] ?? 1);
        $allocations = $data['allocations'] ?? null;
        unset($data['installments'], $data['allocations']);
        $this->assertCanAct($request, 'finance.manage', $data['project_id'] ?? null);

        $created = $this->titles->create($this->model($direction), $data, $installments, $request->user(), $allocations);

        return $this->respond($request, $created[0], 201);
    }

    public function update(TitleRequest $request, string $direction, string $uuid): JsonResponse
    {
        $title = $this->find($request, $direction, $uuid);
        $data = $request->payload();
        $allocations = $data['allocations'] ?? null;
        $changesAllocations = array_key_exists('allocations', $data);
        unset($data['allocations']);
        $this->assertCanAct($request, 'finance.manage', $title->project_id);
        $this->assertNotFromHr($title);
        if (array_key_exists('project_id', $data)) {
            $this->assertCanAct($request, 'finance.manage', $data['project_id']);
        }

        return DB::transaction(function () use ($request, $title, $data, $changesAllocations, $allocations) {
            $updated = $this->titles->update($title, $data, $request->user());
            if ($changesAllocations) {
                $this->allocations->replace($updated, $allocations ?? [], $request->user());
            }

            return $this->respond($request, $updated);
        });
    }

    public function cancel(Request $request, string $direction, string $uuid): JsonResponse
    {
        $title = $this->find($request, $direction, $uuid);
        $this->assertCanAct($request, 'finance.manage', $title->project_id);
        $this->assertNotFromHr($title);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']], attributes: ['reason' => 'motivo'])['reason'];

        return $this->respond($request, $this->titles->cancel($title, $reason, $request->user()));
    }

    public function settle(SettlementRequest $request, string $direction, string $uuid): JsonResponse
    {
        $title = $this->find($request, $direction, $uuid);
        $this->assertCanAct($request, 'finance.pay', $title->project_id);
        $this->settlements->settle($title, $request->payload(), $request->user());

        return $this->respond($request, $title->refresh(), 201);
    }

    // ------------------------------------------------------------ apoio

    /** @return class-string<AccountTitle> */
    private function model(string $direction): string
    {
        return $direction === 'payables' ? AccountPayable::class : AccountReceivable::class;
    }

    private function filter(Builder $query, Request $request): void
    {
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $like = '%'.addcslashes(mb_substr($term, 0, 100), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('description', 'like', $like)->orWhere('document_number', 'like', $like));
        }

        $status = $request->query('status');
        if ($status === 'unsettled') {
            $query->unsettled();
        } elseif ($status === 'overdue') {
            $query->overdue();
        } elseif (in_array($status, AccountTitle::STATUSES, true)) {
            $query->where('status', $status);
        }

        $period = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        if (! empty($period['from'])) {
            $query->whereDate('due_date', '>=', $period['from']);
        }
        if (! empty($period['to'])) {
            $query->whereDate('due_date', '<=', $period['to']);
        }
        if ($request->filled('project_uuid')) {
            $query->where('project_id', Project::query()->where('uuid', $request->query('project_uuid'))->value('id') ?? 0);
        }
    }

    private function find(Request $request, string $direction, string $uuid): AccountTitle
    {
        $title = $this->model($direction)::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canView($request->user(), $title)) {
            throw ApiException::notFound();
        }

        return $title;
    }

    /** Conta criada pelo RH muda só por lá (cancelar o pagamento cancela a conta); aqui apenas se baixa e estorna. */
    private function assertNotFromHr(AccountTitle $title): void
    {
        if ($title->getAttribute('hr_payment_id') !== null) {
            throw new DomainRuleException('Esta conta veio de um pagamento do RH: altere ou cancele pelo menu RH.');
        }
    }

    private function assertCanAct(Request $request, string $permission, ?int $projectId): void
    {
        if (! $this->access->canAct($request->user(), $permission, $projectId)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para esta ação neste lançamento.');
        }
    }

    private function respond(Request $request, AccountTitle $title, int $status = 200): JsonResponse
    {
        $title->load(self::DETAIL_RELATIONS);
        $manage = $this->access->canAct($request->user(), 'finance.manage', $title->project_id);
        $pay = $this->access->canAct($request->user(), 'finance.pay', $title->project_id);

        $manage = $manage && $title->getAttribute('hr_payment_id') === null;

        $resource = (new TitleResource($title))->withAbilities([
            'edit' => $manage && $title->status !== 'canceled',
            'cancel' => $manage && $title->status !== 'canceled' && $title->status !== 'paid' && bccomp((string) $title->amount_paid, '0', 2) === 0,
            'settle' => $pay && in_array($title->status, AccountTitle::OPEN_STATUSES, true),
            'reverse' => $pay,
        ]);

        return response()->json(['data' => $resource], $status);
    }
}
