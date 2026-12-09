<?php

namespace App\Modules\Supplies\Services;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\Resource;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Shared\Support\YearlyCodeGenerator;
use App\Modules\Stock\Services\StockLedger;
use App\Modules\Stock\Services\WarehouseService;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Recebimento de material (Fase 7C, FASE7C_MODELO.md D-P164..D-P166): em partes ou de uma vez, nunca acima do pedido.
 * "Em bom estado" e "avariado" entram no estoque (avariado sinalizado no recebimento); "recusado" só fica registrado.
 * Só material do catálogo entra no estoque (D-P163). Estornar exige que o material ainda esteja no saldo.
 * Quem pode receber é decidido por quem chama (PurchasingAccess).
 */
final class GoodsReceiptService
{
    public const CONDITIONS = ['ok', 'damaged', 'rejected'];

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly WarehouseService $warehouses,
        private readonly PurchaseOrderWorkflow $orders,
        private readonly PurchaseRequestWorkflow $requests,
        private readonly YearlyCodeGenerator $codes,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  array{warehouse_id?: ?int, received_on: string, invoice_number?: ?string, notes?: ?string, lines: list<array{order_item_id: int, quantity: string, condition?: ?string, resource_id?: ?int}>}  $data
     */
    public function receive(PurchaseOrder $order, array $data, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, PurchaseOrder::RECEIVABLE, true)) {
                throw ApiException::unprocessable('invalid_transition', 'Só se recebe material de um pedido emitido.');
            }
            $on = (string) $data['received_on'];
            if ($on > LocalDay::today() || $on < $order->issued_on->toDateString()) {
                throw ApiException::unprocessable('invalid_receipt_date', 'A data do recebimento deve ficar entre a emissão do pedido e hoje.');
            }
            if ($data['lines'] === []) {
                throw new DomainRuleException('Informe ao menos um item recebido.');
            }

            $project = Project::query()->findOrFail($order->project_id);
            $warehouse = isset($data['warehouse_id'])
                ? Warehouse::query()->findOrFail($data['warehouse_id'])
                : $this->warehouses->forProject($project, $actor);
            if ($warehouse->status !== 'active') {
                throw new DomainRuleException('O depósito "'.$warehouse->name.'" está inativo.');
            }
            if ((int) $warehouse->company_id !== (int) $project->company_id) {
                throw new DomainRuleException('O depósito escolhido não é da empresa da obra.');
            }

            $items = PurchaseOrderItem::query()->where('order_id', $order->id)->lockForUpdate()->get()->keyBy('id');
            $rows = [];
            $accepted = [];
            foreach ($data['lines'] as $line) {
                $item = $items->get($line['order_item_id']) ?? throw new DomainRuleException('Item que não pertence a este pedido.');
                $quantity = (string) $line['quantity'];
                if (bccomp($quantity, '0', 4) !== 1) {
                    throw new DomainRuleException("Informe a quantidade recebida de \"{$item->description}\".");
                }
                $condition = $line['condition'] ?? 'ok';
                if (! in_array($condition, self::CONDITIONS, true)) {
                    throw new DomainRuleException('Estado do material inválido.');
                }
                if ($condition !== 'rejected') {
                    $accepted[$item->id] = bcadd($accepted[$item->id] ?? '0', $quantity, 4);
                }
                $rows[] = ['item' => $item, 'quantity' => $quantity, 'condition' => $condition, 'resource_id' => $line['resource_id'] ?? null];
            }
            foreach ($accepted as $id => $quantity) {
                $item = $items[$id];
                $pending = bcsub((string) $item->quantity, (string) $item->quantity_received, 4);
                if (bccomp($quantity, $pending, 4) === 1) {
                    throw new DomainRuleException("\"{$item->description}\": faltam receber ".$this->fmt($pending).' '.$item->unit_code.', e você informou '.$this->fmt($quantity).'.');
                }
            }

            $receipt = new GoodsReceipt;
            $receipt->forceFill(['order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'created_by' => $actor->getKey()]);
            $receipt->fill([
                'code' => $this->codes->next(GoodsReceipt::class, 'REC', YearlyCodeGenerator::yearOf($on)),
                'received_on' => $on, 'invoice_number' => $this->clean($data['invoice_number'] ?? null), 'notes' => $this->clean($data['notes'] ?? null),
            ])->save();

            $stock = [];
            $kept = 0;
            foreach ($rows as $row) {
                $item = $row['item'];
                $inventory = $row['condition'] === 'rejected' ? null : $this->inventoryItem($item, $row['resource_id']);
                $line = new GoodsReceiptItem;
                $line->forceFill(['receipt_id' => $receipt->id, 'order_item_id' => $item->id, 'inventory_item_id' => $inventory?->id,
                    'quantity' => $row['quantity'], 'condition' => $row['condition'], 'unit_cost' => (string) $item->unit_price])->save();
                if ($row['condition'] !== 'rejected') {
                    $item->forceFill(['quantity_received' => bcadd((string) $item->quantity_received, $row['quantity'], 4)])->save();
                    $kept++;
                }
                if ($inventory !== null) {
                    $stock[] = ['item' => $inventory, 'quantity' => $row['quantity'], 'unit_cost' => (string) $item->unit_price];
                }
            }
            if ($kept === 0) {
                throw new DomainRuleException('Todo o material foi recusado: não há o que receber. Recuse o recebimento direto com o fornecedor.');
            }

            if ($stock !== []) {
                $movement = $this->ledger->post($warehouse, 'receipt', $stock, $actor, $on,
                    ['reference_type' => 'goods_receipt', 'reference_id' => $receipt->id, 'project_id' => $order->project_id, 'notes' => "Recebimento {$receipt->code} do pedido {$order->code}"]);
                $receipt->forceFill(['movement_id' => $movement->id])->save();
            }

            $complete = $items->every(fn (PurchaseOrderItem $i) => bccomp((string) $i->quantity_received, (string) $i->quantity, 4) >= 0);
            $this->orders->markReceiving($order, $complete ? 'received' : 'partially_received', 'receive', $actor);

            $this->audit->record(AuditEvent::STOCK_RECEIPT_POSTED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'goods_receipt', entityId: $receipt->id,
                metadata: array_filter(['code' => $receipt->code, 'order' => $order->code, 'warehouse' => $warehouse->code, 'invoice_number' => $receipt->invoice_number,
                    'complete' => $complete, 'not_stocked' => count($rows) - count($stock) - count(array_filter($rows, fn ($r) => $r['condition'] === 'rejected'))]));

            if ($complete) {
                $this->fulfillRequestIfDone($order, $on, $actor);
            }

            return $receipt->refresh();
        });
    }

    /** Estorna o recebimento (D-P166): desfaz a entrada no estoque, se o material ainda estiver no saldo. */
    public function cancel(GoodsReceipt $receipt, string $reason, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $reason, $actor) {
            $receipt = GoodsReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if (! $receipt->isPosted()) {
                throw ApiException::unprocessable('invalid_transition', 'Este recebimento já foi estornado.');
            }
            $reason = trim($reason);
            if ($reason === '') {
                throw ApiException::unprocessable('reason_required', 'Informe o motivo do estorno.');
            }

            $order = PurchaseOrder::query()->whereKey($receipt->order_id)->lockForUpdate()->firstOrFail();
            $wasReceived = $order->status === 'received';

            if ($receipt->movement_id !== null) {
                try {
                    $this->ledger->reverse(InventoryMovement::query()->findOrFail($receipt->movement_id), $actor, LocalDay::today(), "Estorno do recebimento {$receipt->code}: {$reason}");
                } catch (DomainRuleException $e) {
                    throw new DomainRuleException('Não dá para estornar: parte deste material já saiu do estoque. '.$e->getMessage());
                }
            }

            foreach (GoodsReceiptItem::query()->where('receipt_id', $receipt->id)->where('condition', '<>', 'rejected')->get() as $line) {
                $item = PurchaseOrderItem::query()->whereKey($line->order_item_id)->lockForUpdate()->firstOrFail();
                $item->forceFill(['quantity_received' => bcsub((string) $item->quantity_received, (string) $line->quantity, 4)])->save();
            }

            $receipt->forceFill(['status' => 'canceled', 'canceled_by' => $actor->getKey(), 'canceled_at' => now(), 'cancel_reason' => $reason])->save();

            $stillReceived = PurchaseOrderItem::query()->where('order_id', $order->id)->where('quantity_received', '>', 0)->exists();
            $this->orders->markReceiving($order, $stillReceived ? 'partially_received' : 'issued', 'cancel_receipt', $actor, $reason);

            if ($wasReceived) {
                $request = PurchaseRequest::query()->whereKey($order->request_id)->lockForUpdate()->firstOrFail();
                if ($request->status === 'received') {
                    $this->requests->run($request, 'unreceive', $actor, $reason);
                }
            }

            $this->audit->record(AuditEvent::STOCK_RECEIPT_CANCELED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'goods_receipt', entityId: $receipt->id, old: ['status' => 'posted'], new: ['status' => 'canceled'],
                metadata: ['code' => $receipt->code, 'order' => $order->code, 'reason' => $reason]);

            return $receipt->refresh();
        });
    }

    /** D-P165: a solicitação vira "atendida" quando todos os pedidos vivos dela foram recebidos por inteiro. */
    private function fulfillRequestIfDone(PurchaseOrder $order, string $on, User $actor): void
    {
        $request = PurchaseRequest::query()->whereKey($order->request_id)->lockForUpdate()->firstOrFail();
        $open = PurchaseOrder::query()->where('request_id', $request->id)->whereIn('status', PurchaseOrder::LIVE)->where('status', '<>', 'received')->exists();

        if (! $open && in_array($request->status, ['approved', 'ordered'], true)) {
            $this->requests->run($request, 'fulfill', $actor, null, [], $on);
        }
    }

    /** Ficha de estoque do item: do material informado no recebimento ou do material da solicitação; só material. */
    private function inventoryItem(PurchaseOrderItem $item, ?int $resourceId): ?InventoryItem
    {
        $resourceId ??= $item->requestItem?->resource_id;
        if ($resourceId === null) {
            return null;
        }
        $resource = Resource::query()->with('unit')->find($resourceId);
        if ($resource === null || $resource->kind !== 'material') {
            if ($resource !== null) {
                throw new DomainRuleException('Só material do catálogo entra no estoque.');
            }

            return null;
        }

        return InventoryItem::query()->firstOrCreate(['resource_id' => $resource->id], [
            'description' => $resource->name, 'unit_code' => $resource->unit?->code ?? $item->unit_code,
        ]);
    }

    private function clean(?string $value): ?string
    {
        return trim((string) $value) === '' ? null : trim((string) $value);
    }

    private function fmt(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
