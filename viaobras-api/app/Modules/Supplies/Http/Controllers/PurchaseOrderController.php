<?php

namespace App\Modules\Supplies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\FinancialCategory;
use App\Models\GoodsReceipt;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Modules\Registry\Http\Controllers\Concerns\ListsRecords;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Supplies\Http\Requests\PurchaseOrderActionRequest;
use App\Modules\Supplies\Http\Requests\PurchaseOrderRequest;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Supplies\Services\PurchaseOrderBilling;
use App\Modules\Supplies\Services\PurchaseOrderService;
use App\Modules\Supplies\Services\PurchaseOrderWorkflow;
use App\Modules\Supplies\Services\PurchasingAccess;
use App\Modules\Supplies\Services\PurchasingSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos de compra (Fase 7B). Autorização em duas camadas: `supplies.view` na rota e PurchasingAccess por pedido
 * (permissão da ação + acesso por obra). Pedido invisível → 404.
 */
class PurchaseOrderController extends Controller
{
    use ListsRecords;

    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly PurchaseOrderWorkflow $workflow,
        private readonly PurchaseOrderBilling $billing,
        private readonly PurchasingAccess $access,
        private readonly PurchasingSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->access->visible(PurchaseOrder::query()->with(['project', 'supplier', 'request', 'quotation'])->withCount('items')->orderByDesc('id'), $request->user());
        $this->filter($query, $request);
        $page = $query->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));

        return response()->json([
            'data' => $page->getCollection()->map(fn (PurchaseOrder $o) => $this->header($o))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Indicadores do topo, o limite de dois níveis e o número do menu. */
    public function summary(Request $request): JsonResponse
    {
        $base = fn (): Builder => $this->access->visible(PurchaseOrder::query(), $request->user());

        return response()->json(['data' => [
            'pending' => $base()->where('status', 'pending')->count(),
            'approved' => $base()->where('status', 'approved')->count(),
            'issued' => $base()->where('status', 'issued')->count(),
            'awaiting_my_approval' => $this->access->awaitingApproval($request->user()),
            'two_level_limit' => $this->settings->twoLevelLimit(),
        ]]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $uuid));
    }

    /** Pedido direto, sem cotação (D-P158). */
    public function store(PurchaseOrderRequest $request): JsonResponse
    {
        $purchase = PurchaseRequest::query()->where('uuid', $request->validated('request_uuid'))->firstOrFail();
        if (! $this->access->canViewRequest($request->user(), $purchase)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canOrder($request->user(), $purchase)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para pedir nesta obra.');
        }
        $supplier = Supplier::query()->where('uuid', $request->validated('supplier_uuid'))->firstOrFail();

        return $this->respond($request, $this->orders->direct($purchase, $supplier, $request->prices(), $request->headerData(), $request->user()), 201);
    }

    public function update(PurchaseOrderRequest $request, string $uuid): JsonResponse
    {
        $order = $this->changeable($request, $uuid);

        return $this->respond($request, $this->orders->update($order, $request->headerData(), $request->prices(), $request->user()));
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $this->orders->delete($this->changeable($request, $uuid), $request->user());

        return response()->json(null, 204);
    }

    public function workflow(PurchaseOrderActionRequest $request, string $uuid, string $action): JsonResponse
    {
        $found = $this->find($request, $uuid);

        // a permissão depende da situação e do nível: confere com o pedido já travado
        $order = DB::transaction(function () use ($request, $found, $action) {
            $locked = PurchaseOrder::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            if (! $this->access->canRun($request->user(), $locked, $action)) {
                throw ApiException::forbidden('forbidden', 'Você não tem permissão para esta ação neste pedido.');
            }

            return $this->workflow->run($locked, $action, $request->user(), $request->validated('reason'), $request->validated('issued_on'));
        });

        return $this->respond($request, $order);
    }

    /** Lança a conta a pagar no Financeiro (D-P156). */
    public function bill(PurchaseOrderActionRequest $request, string $uuid): JsonResponse
    {
        $order = $this->find($request, $uuid);
        if (! $this->access->canBill($request->user(), $order)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para lançar no Financeiro.');
        }
        $data = $request->payload();
        $this->billing->bill($order, $data['due_date'], $data['category_id'] ?? null, $request->user());

        return $this->respond($request, $order->refresh(), 201);
    }

    // ------------------------------------------------------------ apoio

    private function filter(Builder $query, Request $request): void
    {
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $like = '%'.addcslashes(mb_substr($term, 0, 100), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('code', 'like', $like)
                ->orWhereIn('supplier_id', Supplier::query()->select('id')->where(fn (Builder $s) => $s->where('legal_name', 'like', $like)->orWhere('trade_name', 'like', $like))));
        }
        if (in_array($request->query('status'), PurchaseOrder::STATUSES, true)) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('project_uuid')) {
            $query->where('project_id', Project::query()->where('uuid', $request->query('project_uuid'))->value('id') ?? 0);
        }
        if ($request->filled('request_uuid')) {
            $query->where('request_id', PurchaseRequest::query()->where('uuid', $request->query('request_uuid'))->value('id') ?? 0);
        }
    }

    private function find(Request $request, string $uuid): PurchaseOrder
    {
        $order = PurchaseOrder::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canView($request->user(), $order)) {
            throw ApiException::notFound();
        }

        return $order;
    }

    private function changeable(Request $request, string $uuid): PurchaseOrder
    {
        $order = $this->find($request, $uuid);
        if (! $this->access->canChange($request->user(), $order)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para alterar este pedido.');
        }

        return $order;
    }

    /** @return array<string, mixed> */
    private function header(PurchaseOrder $o): array
    {
        return [
            'uuid' => $o->uuid, 'code' => $o->code, 'status' => $o->status, 'total_value' => (string) $o->total_value,
            'direct' => $o->quotation_id === null, 'two_levels' => $o->two_levels,
            'created_at' => $o->created_at?->toIso8601String(), 'submitted_at' => $o->submitted_at?->toIso8601String(),
            'issued_on' => $o->issued_on?->toDateString(),
            'project' => $o->project?->only(['uuid', 'code', 'name']),
            'supplier' => $o->supplier ? ['uuid' => $o->supplier->uuid, 'name' => $o->supplier->trade_name ?: $o->supplier->legal_name] : null,
            'request' => $o->request ? ['uuid' => $o->request->uuid, 'code' => $o->request->code] : null,
            'quotation' => $o->quotation ? ['uuid' => $o->quotation->uuid, 'code' => $o->quotation->code] : null,
            'items_count' => $o->items_count ?? null,
        ];
    }

    private function respond(Request $request, PurchaseOrder $order, int $status = 200): JsonResponse
    {
        $order->load(['project', 'supplier', 'request', 'quotation', 'creator', 'items.requestItem', 'history.changer', 'approvals.decider', 'payable']);
        $user = $request->user();
        $title = $order->payable !== null && $order->payable->status !== 'canceled' ? $order->payable : null;
        $abilities = $this->access->abilities($user, $order);

        return response()->json(['data' => $this->header($order) + [
            'delivery_days' => $order->delivery_days, 'payment_terms' => $order->payment_terms, 'notes' => $order->notes,
            'two_levels_limit' => $order->two_levels_limit === null ? null : (string) $order->two_levels_limit,
            'created_by' => $order->creator?->only(['uuid', 'name']),
            'documents_count' => DocumentLink::query()->where('linkable_type', 'purchase_order')->where('linkable_id', $order->id)->count(),
            'items' => $order->items->map(fn ($i) => [
                'id' => $i->id, 'description' => $i->description, 'unit_code' => $i->unit_code, 'quantity' => (string) $i->quantity,
                'unit_price' => (string) $i->unit_price, 'total_value' => (string) $i->total_value,
                'quantity_received' => (string) $i->quantity_received, 'in_catalog' => $i->requestItem?->resource_id !== null,
            ])->values(),
            'receipts' => GoodsReceipt::query()->with('warehouse')->where('order_id', $order->id)->orderBy('id')->get()->map(fn (GoodsReceipt $r) => [
                'uuid' => $r->uuid, 'code' => $r->code, 'status' => $r->status, 'received_on' => $r->received_on?->toDateString(),
                'invoice_number' => $r->invoice_number, 'warehouse' => $r->warehouse?->name,
            ])->values(),
            'approvals' => $order->approvals->map(fn ($a) => [
                'cycle' => $a->cycle, 'level' => $a->level, 'note' => $a->note,
                'at' => $a->decided_at?->toIso8601String(), 'by' => $a->decider?->only(['uuid', 'name']),
                'by_creator' => (int) $a->decided_by === (int) $order->created_by,
            ])->values(),
            'history' => $order->history->map(fn ($h) => [
                'action' => $h->action, 'from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason,
                'at' => $h->changed_at?->toIso8601String(), 'by' => $h->changer?->only(['uuid', 'name']),
            ])->values(),
            'title' => $title ? ['uuid' => $title->uuid, 'direction' => 'payables', 'status' => $title->status] : null,
            'categories' => $abilities['bill']
                ? FinancialCategory::query()->where('kind', 'expense')->where('status', 'active')->orderBy('name')->get(['uuid', 'name'])->map->only(['uuid', 'name'])
                : [],
            'today' => LocalDay::today(),
            'abilities' => $abilities,
        ]], $status);
    }
}
