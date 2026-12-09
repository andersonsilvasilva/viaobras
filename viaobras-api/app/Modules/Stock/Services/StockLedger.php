<?php

namespace App\Modules\Stock\Services;

use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Livro de movimentações do estoque (Fase 7C, FASE7C_MODELO.md). ÚNICO ponto que grava movimentação e saldo:
 *  - a movimentação e seus itens só se acrescentam (estorno = outra movimentação que desfaz a primeira);
 *  - o saldo (`inventory_balances`) é atualizado na MESMA transação, com a linha travada, e NUNCA fica negativo (D-P167);
 *  - custo médio ponderado: entrada com custo recalcula; saída e entrada sem custo mantêm.
 * Quem pode movimentar é decidido por quem chama (StockAccess); aqui ficam as regras do dado.
 */
final class StockLedger
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  list<array{item: InventoryItem, quantity: string, unit_cost?: ?string}>  $lines  quantidade ASSINADA (entrada +, saída −)
     * @param  array{reference_type?: ?string, reference_id?: ?int, reverses_id?: ?int, project_id?: ?int, withdrawn_by?: ?string, notes?: ?string}  $meta
     */
    public function post(Warehouse $warehouse, string $kind, array $lines, User $actor, string $occurredOn, array $meta = []): InventoryMovement
    {
        if ($lines === []) {
            throw new DomainRuleException('Informe ao menos um item.');
        }

        return DB::transaction(function () use ($warehouse, $kind, $lines, $actor, $occurredOn, $meta) {
            $merged = [];
            foreach ($lines as $line) {
                $id = $line['item']->id;
                if (bccomp($line['quantity'], '0', 4) === 0) {
                    throw new DomainRuleException('A quantidade não pode ser zero.');
                }
                $merged[$id] ??= ['item' => $line['item'], 'quantity' => '0', 'unit_cost' => $line['unit_cost'] ?? null];
                $merged[$id]['quantity'] = bcadd($merged[$id]['quantity'], $line['quantity'], 4);
            }
            ksort($merged); // ordem fixa de travamento: duas movimentações ao mesmo tempo não se travam uma à outra

            $movement = new InventoryMovement;
            $movement->forceFill([
                'warehouse_id' => $warehouse->id, 'kind' => $kind, 'occurred_on' => $occurredOn, 'created_by' => $actor->getKey(),
                'reference_type' => $meta['reference_type'] ?? null, 'reference_id' => $meta['reference_id'] ?? null,
                'reverses_id' => $meta['reverses_id'] ?? null, 'project_id' => $meta['project_id'] ?? null,
                'withdrawn_by' => $meta['withdrawn_by'] ?? null, 'notes' => $meta['notes'] ?? null,
            ])->save();

            $summary = [];
            foreach ($merged as $line) {
                $quantity = $line['quantity'];
                if (bccomp($quantity, '0', 4) === 0) {
                    continue;
                }
                $balance = InventoryBalance::query()->where('warehouse_id', $warehouse->id)->where('inventory_item_id', $line['item']->id)->lockForUpdate()->first();
                $old = $balance === null ? '0.0000' : (string) $balance->quantity;
                $oldCost = $balance === null ? '0.0000' : (string) $balance->average_cost;
                $new = bcadd($old, $quantity, 4);

                if (bccomp($new, '0', 4) === -1) {
                    throw new DomainRuleException("Saldo insuficiente de \"{$line['item']->description}\": há ".$this->fmt($old).' '.$line['item']->unit_code.', e a movimentação tira '.$this->fmt(ltrim($quantity, '-')).'.');
                }

                $cost = $line['unit_cost'];
                $average = $oldCost;
                if (bccomp($quantity, '0', 4) === 1 && $cost !== null) {
                    $average = bccomp($old, '0', 4) === 0
                        ? bcadd($cost, '0', 4)
                        : Dec::round(Dec::div(Dec::add(Dec::mul($old, $oldCost), Dec::mul($quantity, $cost)), $new), 4);
                }
                if (bccomp($quantity, '0', 4) === -1) {
                    $cost = $oldCost; // a saída sai pelo custo médio
                }

                if ($balance === null) {
                    $balance = new InventoryBalance;
                    $balance->forceFill(['warehouse_id' => $warehouse->id, 'inventory_item_id' => $line['item']->id]);
                }
                $balance->forceFill(['quantity' => $new, 'average_cost' => $average])->save();

                $row = new InventoryMovementItem;
                $row->forceFill(['movement_id' => $movement->id, 'inventory_item_id' => $line['item']->id, 'quantity' => $quantity, 'unit_cost' => $cost])->save();
                $summary[] = ['item' => $line['item']->description, 'quantity' => $quantity, 'balance' => $new];
            }

            $this->audit->record(AuditEvent::STOCK_MOVEMENT_POSTED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'inventory_movement', entityId: $movement->id,
                metadata: array_filter(['kind' => $kind, 'warehouse' => $warehouse->code, 'lines' => $summary, 'notes' => $meta['notes'] ?? null]));

            return $movement->refresh();
        });
    }

    /** Desfaz uma movimentação com outra de sinal contrário (uma só vez; recusa se o saldo não comportar). */
    public function reverse(InventoryMovement $movement, User $actor, string $occurredOn, ?string $notes = null): InventoryMovement
    {
        return DB::transaction(function () use ($movement, $actor, $occurredOn, $notes) {
            if (InventoryMovement::query()->where('reverses_id', $movement->id)->exists()) {
                throw new DomainRuleException('Esta movimentação já foi estornada.');
            }
            $lines = $movement->items()->with('item')->get()
                ->map(fn (InventoryMovementItem $i) => ['item' => $i->item, 'quantity' => bcmul((string) $i->quantity, '-1', 4), 'unit_cost' => null])->all();

            return $this->post(Warehouse::query()->findOrFail($movement->warehouse_id), 'reversal', $lines, $actor, $occurredOn,
                ['reverses_id' => $movement->id, 'notes' => $notes]);
        });
    }

    /** Saldo atual de um material em um depósito. */
    public function balance(Warehouse $warehouse, InventoryItem $item): string
    {
        return (string) (InventoryBalance::query()->where('warehouse_id', $warehouse->id)->where('inventory_item_id', $item->id)->value('quantity') ?? '0.0000');
    }

    private function fmt(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
