<?php

namespace App\Modules\Supplies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Resource;
use App\Models\Warehouse;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Stock\Services\StockAccess;
use App\Modules\Supplies\Http\Requests\GoodsReceiptRequest;
use App\Modules\Supplies\Services\GoodsReceiptService;
use App\Modules\Supplies\Services\PurchasingAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recebimentos de material (Fase 7C). `supplies.view` na rota; receber/estornar exigem `supplies.receive` e nível de
 * edição na obra (PurchasingAccess). Recebimento de pedido que o usuário não vê → 404.
 */
class GoodsReceiptController extends Controller
{
    public function __construct(
        private readonly GoodsReceiptService $receipts,
        private readonly PurchasingAccess $access,
        private readonly StockAccess $stock,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orders = $this->access->visible(PurchaseOrder::query()->select('purchase_orders.id'), $request->user());
        $query = GoodsReceipt::query()->with(['order.project', 'order.supplier', 'warehouse'])->whereIn('order_id', $orders)->orderByDesc('id');
        if ($request->filled('order_uuid')) {
            $query->where('order_id', PurchaseOrder::query()->where('uuid', $request->query('order_uuid'))->value('id') ?? 0);
        }
        if (in_array($request->query('status'), ['posted', 'canceled'], true)) {
            $query->where('status', $request->query('status'));
        }
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $like = '%'.addcslashes(mb_substr($term, 0, 100), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('code', 'like', $like)->orWhere('invoice_number', 'like', $like));
        }
        $page = $query->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));

        return response()->json([
            'data' => $page->getCollection()->map(fn (GoodsReceipt $r) => $this->header($r))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $uuid));
    }

    public function store(GoodsReceiptRequest $request, string $uuid): JsonResponse
    {
        $order = PurchaseOrder::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canView($request->user(), $order)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canReceive($request->user(), $order)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para receber material nesta obra.');
        }

        $data = $request->validated();
        $warehouse = isset($data['warehouse_uuid']) ? Warehouse::query()->where('uuid', $data['warehouse_uuid'])->firstOrFail() : null;
        if ($warehouse !== null && ! $this->stock->canManage($request->user(), $warehouse)) {
            throw ApiException::forbidden('forbidden', 'Você não pode dar entrada neste depósito.');
        }

        $lines = array_map(fn (array $l) => [
            'order_item_id' => (int) $l['order_item_id'], 'quantity' => (string) $l['quantity'], 'condition' => $l['condition'] ?? 'ok',
            'resource_id' => empty($l['resource_uuid']) ? null : Resource::query()->where('uuid', $l['resource_uuid'])->value('id'),
        ], $data['lines']);

        $receipt = $this->receipts->receive($order, [
            'warehouse_id' => $warehouse?->id, 'received_on' => $data['received_on'], 'invoice_number' => $data['invoice_number'] ?? null,
            'notes' => $data['notes'] ?? null, 'lines' => $lines,
        ], $request->user());

        return $this->respond($request, $receipt, 201);
    }

    public function cancel(GoodsReceiptRequest $request, string $uuid): JsonResponse
    {
        $receipt = $this->find($request, $uuid);
        if (! $this->access->canReceive($request->user(), $receipt->order)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para estornar recebimentos nesta obra.');
        }

        return $this->respond($request, $this->receipts->cancel($receipt, $request->validated('reason'), $request->user()));
    }

    private function find(Request $request, string $uuid): GoodsReceipt
    {
        $receipt = GoodsReceipt::query()->with('order')->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canView($request->user(), $receipt->order)) {
            throw ApiException::notFound();
        }

        return $receipt;
    }

    /** @return array<string, mixed> */
    private function header(GoodsReceipt $r): array
    {
        return [
            'uuid' => $r->uuid, 'code' => $r->code, 'status' => $r->status, 'received_on' => $r->received_on?->toDateString(),
            'invoice_number' => $r->invoice_number,
            'order' => $r->order ? ['uuid' => $r->order->uuid, 'code' => $r->order->code] : null,
            'project' => $r->order?->project?->only(['uuid', 'code', 'name']),
            'supplier' => $r->order?->supplier ? ['name' => $r->order->supplier->trade_name ?: $r->order->supplier->legal_name] : null,
            'warehouse' => $r->warehouse ? ['uuid' => $r->warehouse->uuid, 'code' => $r->warehouse->code, 'name' => $r->warehouse->name] : null,
        ];
    }

    private function respond(Request $request, GoodsReceipt $receipt, int $status = 200): JsonResponse
    {
        $receipt->load(['order.project', 'order.supplier', 'warehouse', 'creator', 'canceler', 'items.orderItem', 'items.inventoryItem']);
        $mayChange = $receipt->isPosted() && $this->access->canReceive($request->user(), $receipt->order);

        return response()->json(['data' => $this->header($receipt) + [
            'notes' => $receipt->notes,
            'created_by' => $receipt->creator?->only(['uuid', 'name']),
            'canceled' => $receipt->isPosted() ? null : [
                'at' => $receipt->canceled_at?->toIso8601String(), 'by' => $receipt->canceler?->only(['uuid', 'name']), 'reason' => $receipt->cancel_reason,
            ],
            'documents_count' => DocumentLink::query()->where('linkable_type', 'goods_receipt')->where('linkable_id', $receipt->id)->count(),
            'items' => $receipt->items->map(fn ($i) => [
                'description' => $i->orderItem?->description, 'unit_code' => $i->orderItem?->unit_code, 'quantity' => (string) $i->quantity,
                'condition' => $i->condition, 'unit_cost' => (string) $i->unit_cost, 'stocked' => $i->inventory_item_id !== null,
            ])->values(),
            'abilities' => ['cancel' => $mayChange, 'attach' => $mayChange],
        ]], $status);
    }
}
