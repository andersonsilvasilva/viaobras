<?php

namespace App\Modules\Finance\Services;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\FinancialTransaction;
use App\Models\User;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Shared\Exceptions\DomainRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Casa cada linha do extrato com um lançamento: uma baixa já feita na conta, ou um título em aberto de mesmo valor, que
 * é baixado na data do extrato. Desconciliar só desfaz o vínculo; a baixa continua (correção é estorno).
 */
final class Reconciliation
{
    public function __construct(private readonly SettlementService $settlements) {}

    /**
     * Sugestões por linha pendente, da data mais próxima para a mais distante.
     *
     * @return array<int, list<array<string, mixed>>> indexado pelo id da linha
     */
    public function candidates(BankStatement $statement, string $dateBy, bool $sameDate): array
    {
        $statement->loadMissing('account');
        $from = $statement->period_start->toDateString();
        $to = $statement->period_end->toDateString();
        $date = fn (AccountTitle $t) => ($dateBy === 'competence' ? $t->issue_date : $t->due_date)->toDateString();

        $moves = FinancialTransaction::query()->with(['payable', 'receivable', 'reversal'])
            ->where('account_id', $statement->account_id)->where('kind', '<>', 'reversal')
            ->whereNotIn('id', BankStatementLine::query()->whereNotNull('transaction_id')->select('transaction_id'))
            ->get()->filter(fn (FinancialTransaction $t) => $t->reversal === null)
            ->map(function (FinancialTransaction $t) use ($dateBy, $date) {
                $title = $t->payable ?? $t->receivable;

                return $this->candidate($title, $dateBy === 'confirmation' ? $t->occurred_on->toDateString() : $date($title),
                    ($t->direction === 'out' ? '-' : '').$t->amount, $t->uuid);
            });

        // título em aberto ainda não tem confirmação
        $open = $dateBy === 'confirmation' ? collect() : collect([AccountPayable::class, AccountReceivable::class])
            ->flatMap(fn (string $model) => $model::query()->unsettled()->where('company_id', $statement->account->company_id)->get()->all())
            ->map(fn (AccountTitle $t) => $this->candidate($t, $date($t), ($t instanceof AccountPayable ? '-' : '').$t->balance(), null));

        $all = $moves->concat($open)->filter(fn (array $c) => $c['date'] >= $from && $c['date'] <= $to);

        return $statement->lines->filter(fn (BankStatementLine $l) => ! $this->isReconciled($l))
            ->mapWithKeys(function (BankStatementLine $line) use ($all, $sameDate) {
                $posted = $line->posted_on->toDateString();
                $distance = fn (array $c) => abs((int) CarbonImmutable::parse($posted)->diffInDays($c['date']));

                return [$line->id => $all
                    ->filter(fn (array $c) => Dec::cmp($c['amount'], (string) $line->amount) === 0 && (! $sameDate || $c['date'] === $posted))
                    // baixa já feita vem antes do título em aberto
                    ->sortBy(fn (array $c) => [$c['transaction_uuid'] === null ? 1 : 0, $distance($c)])
                    ->values()->all()];
            })->all();
    }

    public function isReconciled(BankStatementLine $line): bool
    {
        return $line->transaction_id !== null && $line->transaction->reversal === null;
    }

    public function linkTransaction(BankStatementLine $line, FinancialTransaction $transaction): void
    {
        $value = ($transaction->direction === 'out' ? '-' : '').$transaction->amount;
        if ($transaction->account_id !== $line->account_id || $transaction->kind === 'reversal' || $transaction->reversal()->exists()
            || Dec::cmp($value, (string) $line->amount) !== 0) {
            throw new DomainRuleException('O lançamento precisa ser desta conta, com o mesmo valor e sem estorno.');
        }
        if (BankStatementLine::query()->where('transaction_id', $transaction->id)->whereKeyNot($line->id)->exists()) {
            throw new DomainRuleException('Este lançamento já foi conciliado com outra linha do extrato.');
        }
        $line->update(['transaction_id' => $transaction->id]);
    }

    /** Confirma o título pelo valor e pela data do extrato e concilia. */
    public function settleAndLink(BankStatementLine $line, AccountTitle $title, User $actor): void
    {
        if (($title instanceof AccountPayable) !== (Dec::cmp((string) $line->amount, '0') === -1)) {
            throw new DomainRuleException('Saída do banco concilia com despesa; entrada, com receita.');
        }

        DB::transaction(function () use ($line, $title, $actor) {
            $transaction = $this->settlements->settle($title, [
                'account_id' => $line->account_id,
                'amount' => ltrim((string) $line->amount, '-'),
                'occurred_on' => $line->posted_on->toDateString(),
            ], $actor);
            $line->update(['transaction_id' => $transaction->id]);
        });
    }

    /** @return array<string, mixed> */
    private function candidate(AccountTitle $title, string $date, string $amount, ?string $transaction): array
    {
        return [
            'direction' => $title instanceof AccountPayable ? 'payables' : 'receivables',
            'title_uuid' => $title->uuid,
            'transaction_uuid' => $transaction,
            'description' => $title->description,
            'date' => $date,
            'amount' => Dec::round($amount),
            'project_id' => $title->project_id,
        ];
    }

    /** @param Collection<int, BankStatementLine> $lines */
    public function pending(Collection $lines): int
    {
        return $lines->filter(fn (BankStatementLine $l) => ! $this->isReconciled($l))->count();
    }
}
