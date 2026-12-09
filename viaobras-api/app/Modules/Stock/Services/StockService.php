<?php

namespace App\Modules\Stock\Services;

use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Project;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Shared\Support\YearlyCodeGenerator;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Operações manuais de estoque (Fase 7C): saída para a obra, transferência entre depósitos, ajuste (D-P168/D-P169) e
 * estoque mínimo. Toda movimentação passa pelo StockLedger; quem pode fazer é decidido por StockAccess.
 */
final class StockService
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly RegistryService $registry,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly YearlyCodeGenerator $codes,
    ) {}

    /**
     * Saída de material para a obra (quem retirou fica registrado).
     *
     * @param  list<array{item: InventoryItem, quantity: string}>  $lines
     */
    public function issue(Warehouse $warehouse, array $lines, ?Project $project, string $withdrawnBy, string $occurredOn, ?string $notes, User $actor): InventoryMovement
    {
        $this->assertActive($warehouse);
        $this->assertDate($occurredOn);
        $signed = array_map(fn (array $l) => ['item' => $l['item'], 'quantity' => bcmul($this->positive($l['quantity']), '-1', 4)], $lines);

        return $this->ledger->post($warehouse, 'issue', $signed, $actor, $occurredOn,
            ['project_id' => $project?->id, 'withdrawn_by' => trim($withdrawnBy), 'notes' => $notes]);
    }

    /**
     * Transferência entre depósitos da mesma empresa: saída num e entrada no outro (a entrada referencia a saída).
     *
     * @param  list<array{item: InventoryItem, quantity: string}>  $lines
     * @return array{0: InventoryMovement, 1: InventoryMovement}
     */
    public function transfer(Warehouse $from, Warehouse $to, array $lines, string $occurredOn, ?string $notes, User $actor): array
    {
        if ($from->id === $to->id) {
            throw new DomainRuleException('Escolha depósitos diferentes.');
        }
        if ((int) $from->company_id !== (int) $to->company_id) {
            throw new DomainRuleException('Só se transfere entre depósitos da mesma empresa.');
        }
        $this->assertActive($from);
        $this->assertActive($to);
        $this->assertDate($occurredOn);

        return DB::transaction(function () use ($from, $to, $lines, $occurredOn, $notes, $actor) {
            $out = array_map(fn (array $l) => ['item' => $l['item'], 'quantity' => bcmul($this->positive($l['quantity']), '-1', 4)], $lines);
            $outMovement = $this->ledger->post($from, 'transfer_out', $out, $actor, $occurredOn, ['notes' => $notes]);

            // a entrada leva o custo médio do depósito de origem
            $in = [];
            foreach ($lines as $l) {
                $cost = InventoryBalance::query()->where('warehouse_id', $from->id)->where('inventory_item_id', $l['item']->id)->value('average_cost');
                $in[] = ['item' => $l['item'], 'quantity' => $this->positive($l['quantity']), 'unit_cost' => $cost === null ? null : (string) $cost];
            }
            $inMovement = $this->ledger->post($to, 'transfer_in', $in, $actor, $occurredOn,
                ['reference_type' => 'inventory_movement', 'reference_id' => $outMovement->id, 'notes' => $notes]);

            return [$outMovement, $inMovement];
        });
    }

    /**
     * Ajuste: informe a diferença (`delta`) OU a quantidade contada. Perda, avaria ou diferença para menos esperam
     * aprovação de quem tem `stock.adjust`; o resto vale na hora.
     *
     * @param  array{reason: string, delta?: ?string, counted_quantity?: ?string, notes: string}  $data
     */
    public function adjust(Warehouse $warehouse, InventoryItem $item, array $data, User $actor): StockAdjustment
    {
        $this->assertActive($warehouse);
        if (! in_array($data['reason'], StockAdjustment::REASONS, true)) {
            throw new DomainRuleException('Motivo de ajuste inválido.');
        }
        $notes = trim((string) ($data['notes'] ?? ''));
        if ($notes === '') {
            throw new DomainRuleException('Explique o motivo do ajuste.');
        }

        return DB::transaction(function () use ($warehouse, $item, $data, $actor, $notes) {
            $counted = $data['counted_quantity'] ?? null;
            $current = $this->ledger->balance($warehouse, $item);
            $delta = $counted !== null ? bcsub($counted, $current, 4) : ($data['delta'] ?? null);
            if ($delta === null || bccomp($delta, '0', 4) === 0) {
                throw new DomainRuleException($counted !== null ? 'A contagem é igual ao saldo: não há o que ajustar.' : 'Informe a diferença do ajuste.');
            }
            if ($data['reason'] === 'loss' || $data['reason'] === 'damage') {
                if (bccomp($delta, '0', 4) === 1) {
                    throw new DomainRuleException('Perda e avaria diminuem o estoque: informe a diferença negativa.');
                }
            }

            $adjustment = new StockAdjustment;
            $adjustment->forceFill(['warehouse_id' => $warehouse->id, 'inventory_item_id' => $item->id, 'created_by' => $actor->getKey()]);
            $adjustment = $this->registry->create($adjustment, [
                'code' => $this->codes->next(StockAdjustment::class, 'AJU', YearlyCodeGenerator::yearOf(LocalDay::today())),
                'reason' => $data['reason'], 'delta' => bcadd($delta, '0', 4), 'counted_quantity' => $counted, 'notes' => $notes,
            ], $actor);

            if (! $this->needsApproval($adjustment)) {
                $this->apply($adjustment, $warehouse, $item, $actor, false, null);
            }

            return $adjustment->refresh();
        });
    }

    /** Aprova (movimenta) ou recusa um ajuste pendente. Quem criou pode aprovar; fica sinalizado. */
    public function decide(StockAdjustment $adjustment, bool $approve, ?string $note, User $actor): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $approve, $note, $actor) {
            $adjustment = StockAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($adjustment->status !== 'pending') {
                throw ApiException::unprocessable('invalid_transition', 'Este ajuste já foi decidido.');
            }
            $note = trim((string) $note) ?: null;
            if (! $approve && $note === null) {
                throw ApiException::unprocessable('reason_required', 'Informe o motivo da recusa.');
            }

            if ($approve) {
                $this->apply($adjustment, Warehouse::query()->findOrFail($adjustment->warehouse_id), InventoryItem::query()->findOrFail($adjustment->inventory_item_id),
                    $actor, (int) $adjustment->created_by === (int) $actor->getKey(), $note);
            } else {
                $adjustment->forceFill(['status' => 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note])->save();
            }

            $this->audit->record(AuditEvent::STOCK_ADJUSTMENT_DECIDED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'stock_adjustment', entityId: $adjustment->id, old: ['status' => 'pending'], new: ['status' => $adjustment->status],
                metadata: array_filter(['code' => $adjustment->code, 'note' => $note, 'approved_by_creator' => (bool) $adjustment->approved_by_creator]));

            return $adjustment->refresh();
        });
    }

    public function setMinimum(InventoryItem $item, ?string $minimum, User $actor): InventoryItem
    {
        if ($minimum !== null && bccomp($minimum, '0', 4) === -1) {
            throw new DomainRuleException('O estoque mínimo não pode ser negativo.');
        }

        return $this->registry->update($item, ['min_stock' => $minimum], $actor);
    }

    public function needsApproval(StockAdjustment $adjustment): bool
    {
        return in_array($adjustment->reason, ['loss', 'damage'], true) || bccomp((string) $adjustment->delta, '0', 4) === -1;
    }

    private function apply(StockAdjustment $adjustment, Warehouse $warehouse, InventoryItem $item, User $actor, bool $byCreator, ?string $note): void
    {
        $movement = $this->ledger->post($warehouse, 'adjustment', [['item' => $item, 'quantity' => (string) $adjustment->delta]], $actor, LocalDay::today(),
            ['reference_type' => 'stock_adjustment', 'reference_id' => $adjustment->id, 'notes' => $adjustment->notes]);
        $adjustment->forceFill(['status' => 'applied', 'movement_id' => $movement->id, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
            'decision_note' => $note, 'approved_by_creator' => $byCreator])->save();
    }

    private function positive(string $quantity): string
    {
        if (bccomp($quantity, '0', 4) !== 1) {
            throw new DomainRuleException('A quantidade deve ser maior que zero.');
        }

        return $quantity;
    }

    private function assertActive(Warehouse $warehouse): void
    {
        if ($warehouse->status !== 'active') {
            throw new DomainRuleException('O depósito "'.$warehouse->name.'" está inativo.');
        }
    }

    private function assertDate(string $date): void
    {
        if ($date > LocalDay::today()) {
            throw ApiException::unprocessable('invalid_date', 'A data não pode ser futura.');
        }
    }
}
