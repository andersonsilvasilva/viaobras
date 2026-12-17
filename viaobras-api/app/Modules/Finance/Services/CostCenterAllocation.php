<?php

namespace App\Modules\Finance\Services;

use App\Models\CostCenter;
use App\Models\TitleAllocation;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rateio de um título entre centros de custo (8C, D-F11/D-F12). Cada linha é um percentual; a soma é exatamente 100.
 * Título cancelado não muda. Sem linhas, o título fica sem centro de custo. Quem pode mudar é decidido por quem chama.
 */
final class CostCenterAllocation
{
    public const MAX_LINES = 20;

    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * Troca o rateio do título por inteiro.
     *
     * @param  list<array{cost_center_id: int, percent: string}>  $lines
     */
    public function replace(AccountTitle $title, array $lines, User $actor, bool $audited = true): void
    {
        $this->assertLines($lines);
        if ($title->status === 'canceled') {
            throw new DomainRuleException('Título cancelado não pode ser alterado.');
        }

        DB::transaction(function () use ($title, $lines, $actor, $audited) {
            $old = $this->describe($title->allocations()->get());
            $title->allocations()->delete();
            foreach (array_values($lines) as $position => $line) {
                (new TitleAllocation)->forceFill([
                    $title->transactionColumn() => $title->getKey(), 'cost_center_id' => $line['cost_center_id'],
                    'percent' => Dec::round((string) $line['percent']), 'position' => $position,
                ])->save();
            }
            $title->unsetRelation('allocations');
            $new = $this->describe($title->allocations()->get());

            if ($audited && $old !== $new) {
                $this->audit->record(AuditEvent::FINANCE_ALLOCATION_CHANGED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                    entityType: $title->getMorphClass(), entityId: $title->getKey(), old: ['allocations' => $old], new: ['allocations' => $new]);
            }
        });
    }

    /**
     * O valor dividido pelas linhas do rateio: o último centro fica com o que sobrar dos centavos. Sem rateio, vazio.
     *
     * @return array<int, string> centro de custo (id) => valor
     */
    public function split(AccountTitle $title, string $value): array
    {
        $lines = $title->allocations;
        $result = [];
        $given = '0';
        foreach ($lines->values() as $i => $line) {
            $part = $i === $lines->count() - 1
                ? Dec::round(Dec::sub($value, $given))
                : Dec::round(Dec::div(Dec::mul($value, (string) $line->percent), '100'));
            $given = Dec::add($given, $part);
            $result[$line->cost_center_id] = $part;
        }

        return $result;
    }

    /**
     * @param  list<array{cost_center_id: int, percent: string}>  $lines
     */
    private function assertLines(array $lines): void
    {
        if ($lines === []) {
            return;
        }
        if (count($lines) > self::MAX_LINES) {
            throw new DomainRuleException('O rateio aceita até '.self::MAX_LINES.' centros de custo.');
        }
        $ids = array_column($lines, 'cost_center_id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new DomainRuleException('Há centro de custo repetido no rateio.');
        }
        $inactive = CostCenter::query()->whereIn('id', $ids)->where('status', '!=', 'active')->exists();
        if ($inactive) {
            throw new DomainRuleException('Há centro de custo inativo no rateio.');
        }
        if (CostCenter::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw new DomainRuleException('Centro de custo não encontrado.');
        }
        foreach ($lines as $line) {
            if (Dec::cmp((string) $line['percent'], '0') <= 0 || Dec::cmp((string) $line['percent'], '100') > 0) {
                throw new DomainRuleException('O percentual de cada centro de custo vai de 0,01 a 100.');
            }
        }
        $sum = Dec::round(Dec::add('0', ...array_map(fn (array $l) => (string) $l['percent'], $lines)));
        if (Dec::cmp($sum, '100') !== 0) {
            throw new DomainRuleException("Os percentuais do rateio precisam somar 100% (somam {$sum}%).");
        }
    }

    /**
     * @param  Collection<int, TitleAllocation>  $lines
     * @return list<array{cost_center: string, percent: string}>
     */
    private function describe(Collection $lines): array
    {
        $names = CostCenter::query()->whereIn('id', $lines->pluck('cost_center_id'))->pluck('code', 'id');

        return $lines->map(fn (TitleAllocation $l) => ['cost_center' => (string) ($names[$l->cost_center_id] ?? $l->cost_center_id), 'percent' => (string) $l->percent])->values()->all();
    }
}
