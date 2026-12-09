<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementItem;
use App\Models\Project;
use App\Models\StockAdjustment;
use App\Models\Warehouse;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Stock\Http\Requests\StockRequest;
use App\Modules\Stock\Services\StockAccess;
use App\Modules\Stock\Services\StockService;
use App\Modules\Stock\Services\WarehouseService;
use App\Modules\Supplies\Services\LocalDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Estoque (Fase 7C): depósitos, saldos, movimentações, saída, transferência e ajustes. `stock.view` na rota;
 * o que cada um pode fazer: StockAccess (permissão + acesso à obra do depósito).
 */
class StockController extends Controller
{
    public function __construct(
        private readonly StockService $stock,
        private readonly WarehouseService $warehouses,
        private readonly StockAccess $access,
    ) {}

    // ------------------------------------------------------------ depósitos

    public function warehouses(Request $request): JsonResponse
    {
        $query = $this->access->visible(Warehouse::query()->with('project')->orderBy('name'), $request->user());
        if ($request->query('status') === 'active') {
            $query->where('status', 'active');
        }

        return response()->json(['data' => $query->get()->map(fn (Warehouse $w) => $this->warehouse($request, $w))->values()]);
    }

    public function storeWarehouse(StockRequest $request): JsonResponse
    {
        if (! $request->user()->can('stock.manage')) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para criar depósitos.');
        }
        $data = $request->validated();
        $project = isset($data['project_uuid']) ? Project::query()->where('uuid', $data['project_uuid'])->firstOrFail() : null;
        if ($project !== null && ! $this->access->canManage($request->user(), (new Warehouse)->forceFill(['project_id' => $project->id]))) {
            throw ApiException::forbidden('forbidden', 'Você não pode criar depósito nesta obra.');
        }
        $companyId = $project?->company_id ?? Company::query()->where('uuid', $data['company_uuid'] ?? null)->value('id');
        if ($companyId === null) {
            throw new DomainRuleException('Escolha a empresa do depósito.');
        }

        return response()->json(['data' => $this->warehouse($request, $this->warehouses->create((int) $companyId, $project, $data['name'], $request->user()))], 201);
    }

    public function updateWarehouse(StockRequest $request, string $uuid): JsonResponse
    {
        $warehouse = $this->managedWarehouse($request, $uuid);

        return response()->json(['data' => $this->warehouse($request, $this->warehouses->update($warehouse, $request->validated(), $request->user()))]);
    }

    // ------------------------------------------------------------ saldos e movimentações

    public function balances(Request $request): JsonResponse
    {
        $visible = $this->access->visible(Warehouse::query()->select('warehouses.id'), $request->user());
        $query = InventoryBalance::query()->with(['warehouse', 'item'])->whereIn('inventory_balances.warehouse_id', $visible)
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_balances.inventory_item_id')
            ->select('inventory_balances.*')->orderBy('inventory_items.description');
        if ($request->filled('warehouse_uuid')) {
            $query->where('inventory_balances.warehouse_id', Warehouse::query()->where('uuid', $request->query('warehouse_uuid'))->value('id') ?? 0);
        }
        if ($request->filled('project_uuid')) {
            $query->whereIn('inventory_balances.warehouse_id', Warehouse::query()->select('id')
                ->where('project_id', Project::query()->where('uuid', $request->query('project_uuid'))->value('id') ?? 0));
        }
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $query->where('inventory_items.description', 'like', '%'.addcslashes(mb_substr($term, 0, 100), '%_\\').'%');
        }
        if ($request->boolean('below_minimum')) {
            $query->whereNotNull('inventory_items.min_stock')->whereColumn('inventory_balances.quantity', '<', 'inventory_items.min_stock');
        }
        $page = $query->paginate(min(max((int) $request->integer('per_page', 50), 1), 200));

        return response()->json([
            'data' => $page->getCollection()->map(fn (InventoryBalance $b) => [
                'warehouse' => ['uuid' => $b->warehouse->uuid, 'code' => $b->warehouse->code, 'name' => $b->warehouse->name],
                'item' => ['uuid' => $b->item->uuid, 'description' => $b->item->description, 'unit_code' => $b->item->unit_code,
                    'min_stock' => $b->item->min_stock === null ? null : (string) $b->item->min_stock],
                'quantity' => (string) $b->quantity, 'average_cost' => (string) $b->average_cost,
                'total_value' => bcmul((string) $b->quantity, (string) $b->average_cost, 2),
                'below_minimum' => $b->item->min_stock !== null && bccomp((string) $b->quantity, (string) $b->item->min_stock, 4) < 0,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function movements(Request $request): JsonResponse
    {
        $visible = $this->access->visible(Warehouse::query()->select('warehouses.id'), $request->user());
        $query = InventoryMovement::query()->with(['warehouse', 'project', 'creator', 'items.item'])->whereIn('warehouse_id', $visible)->orderByDesc('id');
        if ($request->filled('warehouse_uuid')) {
            $query->where('warehouse_id', Warehouse::query()->where('uuid', $request->query('warehouse_uuid'))->value('id') ?? 0);
        }
        if ($request->filled('item_uuid')) {
            $query->whereIn('id', InventoryMovementItem::query()->select('movement_id')
                ->where('inventory_item_id', InventoryItem::query()->where('uuid', $request->query('item_uuid'))->value('id') ?? 0));
        }
        if ($request->filled('kind')) {
            $query->where('kind', (string) $request->query('kind'));
        }
        $page = $query->paginate(min(max((int) $request->integer('per_page', 50), 1), 200));

        return response()->json([
            'data' => $page->getCollection()->map(fn (InventoryMovement $m) => $this->movement($m))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Números do topo e do menu: abaixo do mínimo e ajustes esperando decisão. */
    public function summary(Request $request): JsonResponse
    {
        $visible = fn () => $this->access->visible(Warehouse::query()->select('warehouses.id'), $request->user());

        return response()->json(['data' => [
            'below_minimum' => InventoryBalance::query()->whereIn('inventory_balances.warehouse_id', $visible())
                ->join('inventory_items', 'inventory_items.id', '=', 'inventory_balances.inventory_item_id')
                ->whereNotNull('inventory_items.min_stock')->whereColumn('inventory_balances.quantity', '<', 'inventory_items.min_stock')->count(),
            'adjustments_pending' => $request->user()->can('stock.adjust')
                ? StockAdjustment::query()->where('status', 'pending')->whereIn('warehouse_id', $visible())->count() : 0,
        ]]);
    }

    public function setMinimum(StockRequest $request, string $uuid): JsonResponse
    {
        if (! $request->user()->can('stock.manage')) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para alterar o estoque mínimo.');
        }
        $item = InventoryItem::query()->where('uuid', $uuid)->firstOrFail();
        $minimum = $request->validated('min_stock');
        $item = $this->stock->setMinimum($item, $minimum === null ? null : (string) $minimum, $request->user());

        return response()->json(['data' => ['uuid' => $item->uuid, 'min_stock' => $item->min_stock === null ? null : (string) $item->min_stock]]);
    }

    // ------------------------------------------------------------ saída e transferência

    public function issue(StockRequest $request): JsonResponse
    {
        $data = $request->validated();
        $warehouse = $this->managedWarehouse($request, $data['warehouse_uuid']);
        $project = isset($data['project_uuid']) ? Project::query()->where('uuid', $data['project_uuid'])->firstOrFail() : null;
        $movement = $this->stock->issue($warehouse, $this->lines($data['lines']), $project, $data['withdrawn_by'], $data['occurred_on'] ?? LocalDay::today(), $data['notes'] ?? null, $request->user());

        return response()->json(['data' => $this->movement($movement->load(['warehouse', 'project', 'creator', 'items.item']))], 201);
    }

    public function transfer(StockRequest $request): JsonResponse
    {
        $data = $request->validated();
        $from = $this->managedWarehouse($request, $data['from_uuid']);
        $to = $this->managedWarehouse($request, $data['to_uuid']);
        [$out, $in] = $this->stock->transfer($from, $to, $this->lines($data['lines']), $data['occurred_on'] ?? LocalDay::today(), $data['notes'] ?? null, $request->user());

        return response()->json(['data' => [
            'out' => $this->movement($out->load(['warehouse', 'project', 'creator', 'items.item'])),
            'in' => $this->movement($in->load(['warehouse', 'project', 'creator', 'items.item'])),
        ]], 201);
    }

    // ------------------------------------------------------------ ajustes

    public function adjustments(Request $request): JsonResponse
    {
        $visible = $this->access->visible(Warehouse::query()->select('warehouses.id'), $request->user());
        $query = StockAdjustment::query()->with(['warehouse', 'item', 'creator', 'decider'])->whereIn('warehouse_id', $visible)->orderByDesc('id');
        if (in_array($request->query('status'), ['pending', 'applied', 'rejected'], true)) {
            $query->where('status', $request->query('status'));
        }
        $page = $query->paginate(min(max((int) $request->integer('per_page', 50), 1), 200));

        return response()->json([
            'data' => $page->getCollection()->map(fn (StockAdjustment $a) => $this->adjustment($request, $a))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function storeAdjustment(StockRequest $request): JsonResponse
    {
        $data = $request->validated();
        $warehouse = $this->managedWarehouse($request, $data['warehouse_uuid']);
        $item = InventoryItem::query()->where('uuid', $data['item_uuid'])->firstOrFail();
        $adjustment = $this->stock->adjust($warehouse, $item, [
            'reason' => $data['reason'], 'delta' => isset($data['delta']) ? (string) $data['delta'] : null,
            'counted_quantity' => isset($data['counted_quantity']) ? (string) $data['counted_quantity'] : null, 'notes' => $data['notes'],
        ], $request->user());

        return response()->json(['data' => $this->adjustment($request, $adjustment->load(['warehouse', 'item', 'creator', 'decider']))], 201);
    }

    public function decideAdjustment(StockRequest $request, string $uuid): JsonResponse
    {
        $adjustment = StockAdjustment::query()->where('uuid', $uuid)->firstOrFail();
        $warehouse = Warehouse::query()->findOrFail($adjustment->warehouse_id);
        if (! $this->access->canView($request->user(), $warehouse)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canDecide($request->user(), $warehouse)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para aprovar ajustes de estoque.');
        }
        $decided = $this->stock->decide($adjustment, (bool) $request->validated('approve'), $request->validated('note'), $request->user());

        return response()->json(['data' => $this->adjustment($request, $decided->load(['warehouse', 'item', 'creator', 'decider']))]);
    }

    // ------------------------------------------------------------ apoio

    /** Depósito que o usuário vê (404 se não) e pode movimentar (403 se não). */
    private function managedWarehouse(Request $request, string $uuid): Warehouse
    {
        $warehouse = Warehouse::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canView($request->user(), $warehouse)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canManage($request->user(), $warehouse)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para movimentar o estoque deste depósito.');
        }

        return $warehouse;
    }

    /**
     * @param  list<array{item_uuid: string, quantity: mixed}>  $lines
     * @return list<array{item: InventoryItem, quantity: string}>
     */
    private function lines(array $lines): array
    {
        $items = InventoryItem::query()->whereIn('uuid', array_column($lines, 'item_uuid'))->get()->keyBy('uuid');

        return array_map(fn (array $l) => ['item' => $items[$l['item_uuid']], 'quantity' => (string) $l['quantity']], $lines);
    }

    /** @return array<string, mixed> */
    private function warehouse(Request $request, Warehouse $w): array
    {
        $w->loadMissing('project');

        return [
            'uuid' => $w->uuid, 'code' => $w->code, 'name' => $w->name, 'status' => $w->status,
            'automatic' => $w->default_for_project_id !== null,
            'project' => $w->project?->only(['uuid', 'code', 'name']),
            'abilities' => $this->access->abilities($request->user(), $w),
        ];
    }

    /** @return array<string, mixed> */
    private function movement(InventoryMovement $m): array
    {
        return [
            'id' => $m->id, 'kind' => $m->kind, 'occurred_on' => $m->occurred_on?->toDateString(), 'notes' => $m->notes, 'withdrawn_by' => $m->withdrawn_by,
            'warehouse' => ['uuid' => $m->warehouse->uuid, 'code' => $m->warehouse->code, 'name' => $m->warehouse->name],
            'project' => $m->project?->only(['uuid', 'code', 'name']), 'by' => $m->creator?->only(['uuid', 'name']),
            'reference' => $m->reference_type, 'reversal' => $m->reverses_id !== null,
            'created_at' => $m->created_at?->toIso8601String(),
            'items' => $m->items->map(fn ($i) => [
                'description' => $i->item?->description, 'unit_code' => $i->item?->unit_code, 'quantity' => (string) $i->quantity,
                'unit_cost' => $i->unit_cost === null ? null : (string) $i->unit_cost,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function adjustment(Request $request, StockAdjustment $a): array
    {
        return [
            'uuid' => $a->uuid, 'code' => $a->code, 'status' => $a->status, 'reason' => $a->reason, 'delta' => (string) $a->delta,
            'counted_quantity' => $a->counted_quantity === null ? null : (string) $a->counted_quantity, 'notes' => $a->notes,
            'decision_note' => $a->decision_note, 'approved_by_creator' => $a->approved_by_creator, 'decided_at' => $a->decided_at?->toIso8601String(),
            'warehouse' => ['uuid' => $a->warehouse->uuid, 'code' => $a->warehouse->code, 'name' => $a->warehouse->name],
            'item' => ['uuid' => $a->item->uuid, 'description' => $a->item->description, 'unit_code' => $a->item->unit_code],
            'created_by' => $a->creator?->only(['uuid', 'name']), 'decided_by' => $a->decider?->only(['uuid', 'name']),
            'created_at' => $a->created_at?->toIso8601String(),
            'can_decide' => $a->status === 'pending' && $this->access->canDecide($request->user(), $a->warehouse),
        ];
    }
}
