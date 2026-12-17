<?php

namespace App\Modules\Contracts\Services;

use App\Models\Contract;
use App\Models\ContractItem;
use App\Models\Measurement;
use App\Models\MeasurementApproval;
use App\Models\MeasurementItem;
use App\Models\MeasurementStatusHistory;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Notifications\Services\Notices;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Medições (Fase 5B, FASE5_MODELO.md). Regras:
 * - só contrato ATIVO é medido; uma medição aberta por contrato (D-P52) e períodos sem sobreposição;
 * - acumulado de cada item fica entre zero e a quantidade contratada atual (D-P53; negativo corrige medição anterior);
 * - valor da linha = arred2(acumulado × preço) − arred2(anterior × preço): a soma fecha exata com o item em 100%;
 * - retenção do contrato sobre o bruto (D-P54);
 * - quem enviou não aprova (D-P56); aprovada é imutável e guarda o hash dos totais.
 * Toda escrita trava o contrato, a mesma trava usada pelos aditivos.
 */
final class MeasurementService
{
    /** ação => [estados de origem, destino] */
    private const STEPS = [
        'submit' => [['draft'], 'submitted'],
        'approve' => [['submitted'], 'approved'],
        'reject' => [['submitted'], 'rejected'],
        'reopen' => [['rejected'], 'draft'],
        'cancel' => [['draft', 'rejected'], 'canceled'],
    ];

    public const ACTIONS = ['submit', 'approve', 'reject', 'reopen', 'cancel'];

    public function __construct(
        private readonly RegistryService $registry,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly Notices $notices,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(Contract $contract, array $data, User $actor): Measurement
    {
        return DB::transaction(function () use ($contract, $data, $actor) {
            $contract = $this->lockActive($contract->id);
            if (Measurement::query()->where('contract_id', $contract->id)->whereIn('status', Measurement::OPEN)->exists()) {
                throw new DomainRuleException('Já há uma medição em aberto neste contrato: aprove ou cancele antes de abrir outra.');
            }
            $this->assertPeriod($contract->id, $data['period_start'], $data['period_end']);

            $measurement = new Measurement;
            $measurement->forceFill([
                'contract_id' => $contract->id, 'created_by' => $actor->getKey(),
                'retention_percent' => (string) $contract->retention_percent,
                'number' => (int) Measurement::query()->where('contract_id', $contract->id)->max('number') + 1,
            ]);

            return $this->registry->create($measurement, $data, $actor);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Measurement $measurement, array $data, User $actor): Measurement
    {
        return DB::transaction(function () use ($measurement, $data, $actor) {
            [, $measurement] = $this->lockDraft($measurement);
            $this->assertPeriod($measurement->contract_id,
                $data['period_start'] ?? $measurement->period_start->toDateString(),
                $data['period_end'] ?? $measurement->period_end->toDateString());

            return $this->registry->update($measurement, $data, $actor);
        });
    }

    /**
     * Substitui as quantidades do período (item sem quantidade, ou zero, fica fora do boletim).
     *
     * @param  list<array{contract_item_id: int, quantity: string|int|float}>  $lines
     */
    public function setQuantities(Measurement $measurement, array $lines): Measurement
    {
        return DB::transaction(function () use ($measurement, $lines) {
            [$contract, $measurement] = $this->lockDraft($measurement);
            $quantities = [];
            foreach ($lines as $line) {
                if (Dec::cmp((string) $line['quantity'], '0') !== 0) {
                    $quantities[(int) $line['contract_item_id']] = (string) $line['quantity'];
                }
            }
            $this->write($contract, $measurement, $quantities);

            return $measurement->refresh();
        });
    }

    public function run(Measurement $measurement, string $action, User $actor, ?string $reason = null): Measurement
    {
        [$from, $to] = self::STEPS[$action];

        $result = DB::transaction(function () use ($measurement, $action, $from, $to, $actor, $reason) {
            $contract = Contract::query()->whereKey($measurement->contract_id)->lockForUpdate()->firstOrFail();
            $measurement = Measurement::query()->whereKey($measurement->id)->lockForUpdate()->firstOrFail();
            $old = $measurement->status;

            if (! in_array($old, $from, true)) {
                throw ApiException::unprocessable('invalid_transition', 'Esta ação não é possível no status atual da medição.');
            }
            if (in_array($action, ['reject', 'cancel'], true) && trim((string) $reason) === '') {
                throw ApiException::unprocessable('reason_required', 'Informe o motivo.');
            }
            if (in_array($action, ['submit', 'approve'], true)) {
                if ($contract->status !== 'active') {
                    throw new DomainRuleException('Só é possível enviar ou aprovar medição de contrato ativo.');
                }
                // refaz anterior, valores e limites: um aditivo pode ter mudado o contrato desde o lançamento
                $this->write($contract, $measurement, MeasurementItem::query()->where('measurement_id', $measurement->id)
                    ->pluck('quantity_period', 'contract_item_id')->map(fn ($q) => (string) $q)->all());
                if (! MeasurementItem::query()->where('measurement_id', $measurement->id)->exists()) {
                    throw ApiException::unprocessable('empty_measurement', 'Informe a quantidade executada em ao menos um item.');
                }
            }
            if ($action === 'approve' && (int) $measurement->submitted_by === (int) $actor->getKey()) {
                throw ApiException::unprocessable('self_approval', 'Quem enviou a medição não pode aprová-la: peça a outra pessoa com essa permissão.');
            }
            if ($action === 'submit') {
                $measurement->forceFill(['submitted_by' => $actor->getKey(), 'submitted_at' => now()]);
            }
            $measurement->forceFill(['status' => $to])->save();

            $hash = null;
            if (in_array($action, ['approve', 'reject'], true)) {
                $hash = $this->hash($measurement);
                (new MeasurementApproval)->forceFill([
                    'measurement_id' => $measurement->id, 'decision' => $to, 'comment' => $reason,
                    'totals_hash' => $hash, 'decided_by' => $actor->getKey(),
                ])->save();
            }
            (new MeasurementStatusHistory)->forceFill([
                'measurement_id' => $measurement->id, 'from_status' => $old, 'to_status' => $to,
                'changed_by' => $actor->getKey(), 'reason' => $reason,
            ])->save();

            $this->audit->record(AuditEvent::MEASUREMENT_STATUS_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: 'measurement', entityId: $measurement->id, old: ['status' => $old], new: ['status' => $to],
                metadata: array_filter(['action' => $action, 'reason' => $reason, 'number' => $measurement->number,
                    'net_value' => (string) $measurement->net_value, 'totals_hash' => $hash]));

            return $measurement->refresh();
        });

        match ($action) {
            'submit' => $this->notices->measurementSubmitted($result, $actor),
            'approve', 'reject' => $this->notices->measurementDecided($result, $action, $reason),
            default => null,
        };

        return $result;
    }

    /**
     * Quantidade já aprovada por item do contrato. Com $before, só as medições anteriores àquele número.
     *
     * @return array<int, string>
     */
    public function approvedQuantities(int $contractId, ?int $before = null): array
    {
        $sums = [];
        $rows = MeasurementItem::query()->whereHas('measurement', fn ($q) => $q->where('contract_id', $contractId)->where('status', 'approved')
            ->when($before !== null, fn ($w) => $w->where('number', '<', $before)))->get(['contract_item_id', 'quantity_period']);
        foreach ($rows as $row) {
            $sums[$row->contract_item_id] = Dec::add($sums[$row->contract_item_id] ?? '0', (string) $row->quantity_period);
        }

        return $sums;
    }

    /** @param array<int, string> $quantities por id de item do contrato */
    private function write(Contract $contract, Measurement $measurement, array $quantities): void
    {
        $items = ContractItem::query()->where('contract_id', $contract->id)->whereKey(array_keys($quantities))->get()->keyBy('id');
        $approved = $this->approvedQuantities($contract->id, $measurement->number);
        $rows = [];
        $gross = '0';

        foreach ($quantities as $itemId => $quantity) {
            $item = $items->get($itemId) ?? throw new DomainRuleException('Item não pertence a este contrato.');
            $previous = $approved[$itemId] ?? '0';
            $accumulated = Dec::add($previous, $quantity);
            if (Dec::cmp($accumulated, (string) $item->quantity) > 0) {
                throw new DomainRuleException("O item \"{$item->description}\" passaria da quantidade contratada. Para medir mais, faça um aditivo.");
            }
            if (Dec::cmp($accumulated, '0') < 0) {
                throw new DomainRuleException("A correção do item \"{$item->description}\" é maior que o já medido.");
            }
            $value = Dec::sub(Dec::round(Dec::mul($accumulated, (string) $item->unit_price)), Dec::round(Dec::mul($previous, (string) $item->unit_price)));
            $gross = Dec::add($gross, $value);
            $rows[] = ['contract_id' => $contract->id, 'measurement_id' => $measurement->id, 'contract_item_id' => $item->id,
                'quantity_previous' => $previous, 'quantity_period' => $quantity, 'unit_price' => (string) $item->unit_price, 'value' => Dec::round($value)];
        }

        MeasurementItem::query()->where('measurement_id', $measurement->id)->delete();
        foreach ($rows as $row) {
            (new MeasurementItem)->forceFill($row)->save();
        }

        $retention = Dec::round(Dec::div(Dec::mul($gross, (string) $measurement->retention_percent), '100'));
        $measurement->forceFill(['gross_value' => Dec::round($gross), 'retention_value' => $retention,
            'net_value' => Dec::round(Dec::sub($gross, $retention))])->save();
    }

    private function hash(Measurement $measurement): string
    {
        $lines = MeasurementItem::query()->where('measurement_id', $measurement->id)->orderBy('contract_item_id')->get()
            ->map(fn ($i) => [$i->contract_item_id, (string) $i->quantity_previous, (string) $i->quantity_period, (string) $i->unit_price, (string) $i->value])->all();

        return hash('sha256', json_encode([
            'number' => $measurement->number, 'lines' => $lines, 'gross' => (string) $measurement->gross_value,
            'retention' => (string) $measurement->retention_value, 'net' => (string) $measurement->net_value,
        ]));
    }

    private function assertPeriod(int $contractId, string $start, string $end): void
    {
        if ($end < $start) {
            throw new DomainRuleException('O fim do período não pode ser antes do início.');
        }
        $last = Measurement::query()->where('contract_id', $contractId)->where('status', 'approved')->max('period_end');
        if ($last !== null && $start <= substr((string) $last, 0, 10)) {
            throw new DomainRuleException('O período precisa começar depois do fim da última medição aprovada.');
        }
    }

    private function lockActive(int $contractId): Contract
    {
        $contract = Contract::query()->whereKey($contractId)->lockForUpdate()->firstOrFail();
        if ($contract->status !== 'active') {
            throw new DomainRuleException('Só contrato ativo é medido.');
        }

        return $contract;
    }

    /** @return array{0: Contract, 1: Measurement} */
    private function lockDraft(Measurement $measurement): array
    {
        $contract = $this->lockActive($measurement->contract_id);
        $measurement = Measurement::query()->whereKey($measurement->id)->lockForUpdate()->firstOrFail();
        if ($measurement->status !== 'draft') {
            throw new DomainRuleException('Só medição em rascunho pode ser alterada.');
        }

        return [$contract, $measurement];
    }
}
