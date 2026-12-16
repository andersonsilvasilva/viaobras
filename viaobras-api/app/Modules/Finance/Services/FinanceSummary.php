<?php

namespace App\Modules\Finance\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AccountTransfer;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Models\User;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Supplies\Services\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resumo do Financeiro, sempre calculado dos títulos e das movimentações (D-09). Totais de títulos respeitam o acesso
 * por obra; saldo e fluxo de caixa só para quem vê a organização inteira (D-F03).
 */
final class FinanceSummary
{
    /** Meses do fluxo de caixa: os anteriores mostram o realizado; o atual e os próximos, também o previsto. */
    private const MONTHS_BACK = 2;

    private const MONTHS_AHEAD = 3;

    public function __construct(private readonly FinanceAccess $access) {}

    /** @return array<string, mixed> */
    public function for(User $user, bool $withCashFlow = true): array
    {
        $today = LocalDay::today();
        $organization = $this->access->seesWholeOrganization($user);

        return [
            'date' => $today,
            'payables' => $this->titles(AccountPayable::query(), $user, $today),
            'receivables' => $this->titles(AccountReceivable::query(), $user, $today),
            'balance' => $organization ? $this->balance() : null,
            'cash_flow' => $organization && $withCashFlow ? $this->cashFlow($today) : null,
        ];
    }

    /** Saldo atual de cada conta: saldo inicial + entradas − saídas. @return array<int, string> id => saldo */
    public function balances(): array
    {
        $moved = FinancialTransaction::query()
            ->selectRaw("account_id, sum(case when direction = 'in' then amount else -amount end) as net")
            ->groupBy('account_id')->pluck('net', 'account_id');

        // transferências não canceladas: saem da origem e entram no destino (a soma de todas as contas não muda)
        $out = AccountTransfer::query()->active()->selectRaw('from_account_id as id, sum(amount) as total')->groupBy('from_account_id')->pluck('total', 'id');
        $in = AccountTransfer::query()->active()->selectRaw('to_account_id as id, sum(amount) as total')->groupBy('to_account_id')->pluck('total', 'id');

        return FinancialAccount::query()->get(['id', 'opening_balance'])
            ->mapWithKeys(fn (FinancialAccount $a) => [$a->id => Dec::round(Dec::sub(Dec::add((string) $a->opening_balance, (string) $moved->get($a->id, '0'), (string) $in->get($a->id, '0')), (string) $out->get($a->id, '0')))])
            ->all();
    }

    private function balance(): string
    {
        return Dec::round(Dec::add('0', ...array_values($this->balances())));
    }

    /** @return array{open: array{count: int, value: string}, overdue: array{count: int, value: string}, next_7_days: array{count: int, value: string}} */
    private function titles(Builder $query, User $user, string $today): array
    {
        $open = $this->access->visible($query, $user)->unsettled()
            ->get(['id', 'status', 'due_date', 'amount', 'interest', 'penalty', 'discount', 'retention_total', 'amount_paid']);
        $week = CarbonImmutable::parse($today)->addDays(7)->toDateString();
        $total = fn ($rows) => [
            'count' => $rows->count(),
            'value' => Dec::round(Dec::add('0', ...$rows->map->balance()->all())),
        ];

        return [
            'open' => $total($open),
            'overdue' => $total($open->filter(fn ($t) => $t->due_date->toDateString() < $today)),
            'next_7_days' => $total($open->filter(fn ($t) => $t->due_date->toDateString() >= $today && $t->due_date->toDateString() <= $week)),
        ];
    }

    /**
     * Por mês: realizado (movimentações, estornos descontados no sentido original) e previsto (saldo dos títulos em
     * aberto pelo vencimento; os vencidos entram no mês atual).
     *
     * @return list<array<string, string>>
     */
    private function cashFlow(string $today): array
    {
        $current = CarbonImmutable::parse($today)->startOfMonth();
        $months = collect(range(-self::MONTHS_BACK, self::MONTHS_AHEAD))
            ->mapWithKeys(fn (int $i) => [$current->addMonthsNoOverflow($i)->format('Y-m') => [
                'month' => $current->addMonthsNoOverflow($i)->format('Y-m'),
                'realized_in' => '0', 'realized_out' => '0', 'forecast_in' => '0', 'forecast_out' => '0',
            ]])->all();

        $transactions = FinancialTransaction::query()
            ->whereDate('occurred_on', '>=', $current->subMonthsNoOverflow(self::MONTHS_BACK)->toDateString())
            ->get(['kind', 'direction', 'amount', 'occurred_on']);
        foreach ($transactions as $t) {
            $month = $t->occurred_on->format('Y-m');
            if (! isset($months[$month])) {
                continue;
            }
            // estorno abate o lado do movimento original (um pagamento estornado diminui as saídas)
            $reversal = $t->kind === 'reversal';
            $side = ($t->direction === 'in') !== $reversal ? 'realized_in' : 'realized_out';
            $months[$month][$side] = Dec::add($months[$month][$side], $reversal ? '-'.$t->amount : (string) $t->amount);
        }

        foreach (['forecast_in' => AccountReceivable::class, 'forecast_out' => AccountPayable::class] as $side => $model) {
            foreach ($model::query()->unsettled()->get() as $title) {
                $month = max($title->due_date->format('Y-m'), $current->format('Y-m'));
                if (isset($months[$month])) {
                    $months[$month][$side] = Dec::add($months[$month][$side], $title->balance());
                }
            }
        }

        return array_values(array_map(fn (array $m) => [
            'month' => $m['month'],
            'realized_in' => Dec::round($m['realized_in']), 'realized_out' => Dec::round($m['realized_out']),
            'forecast_in' => Dec::round($m['forecast_in']), 'forecast_out' => Dec::round($m['forecast_out']),
        ], $months));
    }
}
