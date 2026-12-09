<?php

namespace App\Modules\Supplies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\QuotationPrice;
use App\Models\QuotationSupplier;
use App\Models\Supplier;
use App\Modules\Registry\Http\Controllers\Concerns\ListsRecords;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Supplies\Http\Requests\QuotationRequest;
use App\Modules\Supplies\Services\PurchaseOrderService;
use App\Modules\Supplies\Services\PurchasingAccess;
use App\Modules\Supplies\Services\QuotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Cotações (Fase 7B). Autorização em duas camadas: `supplies.view` na rota e PurchasingAccess por cotação (permissão
 * `supplies.quote` + acesso à obra). Cotação invisível → 404.
 */
class QuotationController extends Controller
{
    use ListsRecords;

    public function __construct(
        private readonly QuotationService $quotations,
        private readonly PurchaseOrderService $orders,
        private readonly PurchasingAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->access->visibleQuotations(Quotation::query()->with('request.project')->orderByDesc('id'), $request->user());
        if (in_array($request->query('status'), ['open', 'closed', 'canceled'], true)) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('request_uuid')) {
            $query->where('request_id', PurchaseRequest::query()->where('uuid', $request->query('request_uuid'))->value('id') ?? 0);
        }

        $page = $query->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));

        return response()->json([
            'data' => $page->getCollection()->map(fn (Quotation $q) => $this->header($q))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return $this->respond($request, $this->find($request, $uuid));
    }

    public function store(QuotationRequest $request): JsonResponse
    {
        $purchase = PurchaseRequest::query()->where('uuid', $request->validated('request_uuid'))->firstOrFail();
        if (! $this->access->canViewRequest($request->user(), $purchase)) {
            throw ApiException::notFound();
        }
        if (! $this->access->canQuote($request->user(), $purchase)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para cotar nesta obra.');
        }

        return $this->respond($request, $this->quotations->open($purchase, $request->validated('notes'), $request->user()), 201);
    }

    /** Inclui ou atualiza a proposta de um fornecedor (preço de cada item). */
    public function saveSupplier(QuotationRequest $request, string $uuid): JsonResponse
    {
        $quotation = $this->manageable($request, $uuid);
        $supplier = Supplier::query()->where('uuid', $request->validated('supplier_uuid'))->firstOrFail();
        $this->quotations->saveSupplier($quotation, $supplier, $request->safe()->only(['delivery_days', 'payment_terms', 'notes']), $request->prices(), $request->user());

        return $this->respond($request, $quotation->refresh());
    }

    public function removeSupplier(Request $request, string $uuid, string $supplierUuid): JsonResponse
    {
        $quotation = $this->manageable($request, $uuid);
        $line = QuotationSupplier::query()->where('quotation_id', $quotation->id)
            ->whereIn('supplier_id', Supplier::query()->select('id')->where('uuid', $supplierUuid))->firstOrFail();
        $this->quotations->removeSupplier($quotation, $line, $request->user());

        return $this->respond($request, $quotation->refresh());
    }

    public function cancel(QuotationRequest $request, string $uuid): JsonResponse
    {
        $quotation = $this->manageable($request, $uuid);

        return $this->respond($request, $this->quotations->cancel($quotation, $request->validated('reason'), $request->user()));
    }

    /** Gera os pedidos: cada item no fornecedor escolhido; um pedido por fornecedor. */
    public function order(QuotationRequest $request, string $uuid): JsonResponse
    {
        $quotation = $this->manageable($request, $uuid);
        if (! $request->user()->can('supplies.order')) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para gerar pedidos.');
        }

        $suppliers = Supplier::query()->whereIn('uuid', collect($request->validated('choices'))->pluck('supplier_uuid'))->pluck('id', 'uuid');
        $choices = collect($request->validated('choices'))->mapWithKeys(fn (array $c) => [(int) $c['item_id'] => (int) $suppliers[$c['supplier_uuid']]])->all();
        $this->orders->fromQuotation($quotation, $choices, $request->user());

        return $this->respond($request, $quotation->refresh());
    }

    // ------------------------------------------------------------ apoio

    private function find(Request $request, string $uuid): Quotation
    {
        $quotation = Quotation::query()->where('uuid', $uuid)->firstOrFail();
        if (! $this->access->canViewQuotation($request->user(), $quotation)) {
            throw ApiException::notFound();
        }

        return $quotation;
    }

    private function manageable(Request $request, string $uuid): Quotation
    {
        $quotation = $this->find($request, $uuid);
        if (! $this->access->canManageQuotation($request->user(), $quotation)) {
            throw ApiException::forbidden('forbidden', 'Você não tem permissão para alterar esta cotação.');
        }

        return $quotation;
    }

    /** @return array<string, mixed> */
    private function header(Quotation $q): array
    {
        $request = $q->request;

        return [
            'uuid' => $q->uuid, 'code' => $q->code, 'status' => $q->status,
            'created_at' => $q->created_at?->toIso8601String(), 'closed_at' => $q->closed_at?->toIso8601String(),
            'request' => $request ? ['uuid' => $request->uuid, 'code' => $request->code, 'status' => $request->status] : null,
            'project' => $request?->project?->only(['uuid', 'code', 'name']),
        ];
    }

    private function respond(Request $request, Quotation $quotation, int $status = 200): JsonResponse
    {
        $quotation->load(['request.project', 'creator', 'suppliers.supplier']);
        $purchase = $quotation->request;
        $items = $this->quotations->orderable($purchase);
        $prices = QuotationPrice::query()->whereIn('quotation_supplier_id', $quotation->suppliers->pluck('id'))->get()
            ->groupBy('request_item_id');

        $matrix = $items->map(function ($item) use ($quotation, $prices) {
            $byItem = $prices->get($item->id, collect())->keyBy('quotation_supplier_id');
            $given = $quotation->suppliers->mapWithKeys(fn (QuotationSupplier $s) => [$s->supplier->uuid => $byItem->has($s->id) ? (string) $byItem[$s->id]->unit_price : null]);
            $lowest = $given->filter()->sort(fn ($a, $b) => bccomp($a, $b, 4))->keys()->first();

            return ['id' => $item->id, 'description' => $item->description, 'unit_code' => $item->unit_code,
                'quantity' => (string) $item->approved_quantity, 'prices' => $given, 'lowest' => $lowest];
        })->values();

        return response()->json(['data' => $this->header($quotation) + [
            'notes' => $quotation->notes, 'cancel_reason' => $quotation->cancel_reason,
            'created_by' => $quotation->creator?->only(['uuid', 'name']),
            'items' => $matrix,
            'suppliers' => $quotation->suppliers->map(fn (QuotationSupplier $s) => [
                'uuid' => $s->supplier->uuid, 'name' => $s->supplier->trade_name ?: $s->supplier->legal_name,
                'delivery_days' => $s->delivery_days, 'payment_terms' => $s->payment_terms, 'notes' => $s->notes,
                'total' => $this->totalFor($s, $matrix),
            ])->values(),
            'orders' => PurchaseOrder::query()->where('quotation_id', $quotation->id)->with('supplier')->orderBy('id')->get()
                ->map(fn (PurchaseOrder $o) => ['uuid' => $o->uuid, 'code' => $o->code, 'status' => $o->status, 'total_value' => (string) $o->total_value,
                    'supplier' => $o->supplier?->only(['uuid', 'legal_name', 'trade_name'])])->values(),
            'abilities' => $this->access->quotationAbilities($request->user(), $quotation),
        ]], $status);
    }

    /** Total do fornecedor só quando ele cotou TODOS os itens (senão a comparação seria injusta). */
    private function totalFor(QuotationSupplier $line, Collection $matrix): ?string
    {
        $uuid = $line->supplier->uuid;
        if ($matrix->isEmpty() || $matrix->contains(fn (array $row) => $row['prices'][$uuid] === null)) {
            return null;
        }

        return $matrix->reduce(fn (string $sum, array $row) => bcadd($sum, bcadd(bcmul($row['quantity'], $row['prices'][$uuid], 8), '0.005', 2), 2), '0.00');
    }
}
