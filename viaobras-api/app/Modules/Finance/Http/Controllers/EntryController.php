<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\Project;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Http\Resources\TitleResource;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\CostCenterAllocation;
use App\Modules\Finance\Services\FinanceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Lançamentos: a pagar e a receber numa lista só, com filtros e os totais do que foi filtrado (geral, por categoria e
 * por obra). "Em aberto" é o que falta; "confirmada", o que já foi baixado. Cancelados ficam fora dos totais.
 * O período vale pela data escolhida (vencimento, competência = emissão, ou confirmação = última baixa); o saldo anterior
 * soma o que vem antes dele e cada linha traz o saldo acumulado (receitas menos despesas).
 */
class EntryController extends Controller
{
    public function __construct(private readonly FinanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'direction' => ['nullable', Rule::in(['payables', 'receivables'])],
            'status' => ['nullable', Rule::in(['unsettled', 'overdue', 'paid', 'canceled'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'date_by' => ['nullable', Rule::in(['due', 'competence', 'confirmation'])],
            'category_uuids' => ['nullable', 'string', 'max:4000'],
            'project_uuids' => ['nullable', 'string', 'max:4000'],
            'cost_center_uuids' => ['nullable', 'string', 'max:4000'],
            'company_uuid' => ['nullable', 'uuid'],
            'customer_uuid' => ['nullable', 'uuid'],
            'account_uuid' => ['nullable', 'uuid'],
            'method' => ['nullable', Rule::in(FinancialTransaction::METHODS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $dateBy = $filters['date_by'] ?? 'due';
        $all = $this->titles(AccountPayable::query(), $request, $filters)
            ->concat($this->titles(AccountReceivable::query(), $request, $filters))
            ->map(fn (AccountTitle $t) => ['title' => $t, 'date' => $this->date($t, $dateBy)])
            // pela confirmação, quem ainda não teve baixa não tem data
            ->filter(fn (array $row) => $row['date'] !== null)
            ->sortBy(fn (array $row) => [$row['date'], $row['title']->description, $row['title']->id])
            ->values();

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $previous = $this->net($all->filter(fn (array $row) => $from !== null && $row['date'] < $from)->pluck('title'));
        $rows = $all->filter(fn (array $row) => ($from === null || $row['date'] >= $from) && ($to === null || $row['date'] <= $to))->values();
        $titles = $rows->pluck('title');

        $balance = $previous;
        $rows = $rows->map(function (array $row) use (&$balance) {
            $balance = Dec::round(Dec::add($balance, $this->net(collect([$row['title']]))));

            return [...$row, 'running' => $balance];
        });

        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);

        return response()->json([
            'data' => $rows->forPage($page, $perPage)->values()->map(fn (array $row) => [
                ...(new TitleResource($row['title']->withoutRelation('transactions')))->resolve($request),
                'entry_date' => $row['date'],
                'running_balance' => $row['running'],
            ])->all(),
            'previous_balance' => $previous,
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil($titles->count() / $perPage)), 'total' => $titles->count()],
            'totals' => $this->totals($titles),
            'by_category' => $this->groups($titles, fn (AccountTitle $t) => $t->category?->name, 'Sem categoria'),
            'by_project' => $this->groups($titles, fn (AccountTitle $t) => $t->project?->name, 'Sem obra'),
            'by_cost_center' => $this->costCenterGroups($titles),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, AccountTitle>
     */
    private function titles(Builder $query, Request $request, array $filters): Collection
    {
        $payable = $query->getModel() instanceof AccountPayable;
        $direction = $filters['direction'] ?? null;
        // filtrar por cliente só faz sentido no que há a receber
        if (($direction !== null && $direction !== ($payable ? 'payables' : 'receivables')) || ($payable && ! empty($filters['customer_uuid']))) {
            return collect();
        }

        $query = $this->access->visible($query, $request->user())
            ->with(['party', 'company', 'project', 'category', 'allocations.costCenter', 'transactions.reversal', ...($payable ? ['employee', 'hrPayment'] : [])]);

        $status = $filters['status'] ?? null;
        match ($status) {
            'unsettled' => $query->unsettled(),
            'overdue' => $query->overdue(),
            null => $query->where('status', '<>', 'canceled'),
            default => $query->where('status', $status),
        };

        if (($term = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('description', 'like', $like)->orWhere('document_number', 'like', $like));
        }

        $this->whereAnyOf($query, 'category_id', FinancialCategory::query(), $filters['category_uuids'] ?? null);
        $this->whereAnyOf($query, 'project_id', Project::query(), $filters['project_uuids'] ?? null);
        $this->whereCostCenter($query, $filters['cost_center_uuids'] ?? null);
        $this->whereAnyOf($query, 'company_id', Company::query(), $filters['company_uuid'] ?? null);
        if (! $payable) {
            $this->whereAnyOf($query, 'customer_id', Customer::query()->withTrashed(), $filters['customer_uuid'] ?? null);
        }

        $account = $filters['account_uuid'] ?? null;
        $method = $filters['method'] ?? null;
        if ($account !== null || $method !== null) {
            $accountId = $account === null ? null : (int) FinancialAccount::query()->where('uuid', $account)->value('id');
            // baixa estornada não conta
            $query->whereHas('transactions', fn (Builder $t) => $t->where('kind', '<>', 'reversal')->whereDoesntHave('reversal')
                ->when($accountId !== null, fn (Builder $w) => $w->where('account_id', $accountId))
                ->when($method !== null, fn (Builder $w) => $w->where('method', $method)));
        }

        return $query->get()->toBase();
    }

    private function date(AccountTitle $title, string $dateBy): ?string
    {
        return match ($dateBy) {
            'competence' => $title->issue_date->toDateString(),
            'confirmation' => $title->transactions->filter(fn (FinancialTransaction $t) => $t->kind !== 'reversal' && $t->reversal === null)
                ->max(fn (FinancialTransaction $t) => $t->occurred_on->toDateString()),
            default => $title->due_date->toDateString(),
        };
    }

    /**
     * Receitas menos despesas: de cada lançamento, o que já foi baixado mais o que falta.
     *
     * @param  Collection<int, AccountTitle>  $titles
     */
    private function net(Collection $titles): string
    {
        return Dec::round(Dec::add('0', ...$titles->map(function (AccountTitle $t) {
            $value = $t->status === 'canceled' ? '0' : Dec::add($t->balance(), (string) $t->amount_paid);

            return $t instanceof AccountPayable ? Dec::sub('0', $value) : $value;
        })->values()->all()));
    }

    /** Filtro de vários itens por uuid separados por vírgula; `none` pede os lançamentos sem o item. */
    private function whereAnyOf(Builder $query, string $column, Builder $source, ?string $list): void
    {
        if ($list === null || $list === '') {
            return;
        }
        $uuids = explode(',', $list);
        $ids = $source->whereIn('uuid', $uuids)->pluck('id')->all();
        // a categoria escolhida traz as subcategorias dela
        if ($column === 'category_id') {
            $ids = FinancialCategory::withDescendants($ids);
        }

        $query->where(fn (Builder $w) => $w->whereIn($column, $ids)
            ->when(in_array('none', $uuids, true), fn (Builder $n) => $n->orWhereNull($column)));
    }

    /** Lançamentos com parte em algum dos centros de custo escolhidos; `none` pede os sem centro de custo. */
    private function whereCostCenter(Builder $query, ?string $list): void
    {
        if ($list === null || $list === '') {
            return;
        }
        $uuids = explode(',', $list);
        $ids = CostCenter::query()->whereIn('uuid', $uuids)->pluck('id')->all();
        $query->where(fn (Builder $w) => $w->whereHas('allocations', fn (Builder $a) => $a->whereIn('cost_center_id', $ids))
            ->when(in_array('none', $uuids, true), fn (Builder $n) => $n->orDoesntHave('allocations')));
    }

    /**
     * Receitas e despesas por centro de custo: o valor de cada lançamento (baixado mais o que falta) dividido pelo rateio.
     * Sem rateio, vai para "Sem centro de custo".
     *
     * @param  Collection<int, AccountTitle>  $titles
     */
    private function costCenterGroups(Collection $titles): array
    {
        $allocation = app(CostCenterAllocation::class);
        $sums = [];
        foreach ($titles->filter(fn (AccountTitle $t) => $t->status !== 'canceled') as $title) {
            $value = Dec::add($title->balance(), (string) $title->amount_paid);
            $side = $title instanceof AccountPayable ? 'expense' : 'income';
            $names = $title->allocations->mapWithKeys(fn ($l) => [$l->cost_center_id => $l->costCenter ? "{$l->costCenter->code} — {$l->costCenter->name}" : "#{$l->cost_center_id}"]);
            $parts = $names->isEmpty() ? ['Sem centro de custo' => $value] : collect($allocation->split($title, $value))->mapWithKeys(fn (string $v, int $id) => [$names[$id] => $v])->all();
            foreach ($parts as $name => $part) {
                $sums[$name][$side] = Dec::add($sums[$name][$side] ?? '0', $part);
            }
        }
        ksort($sums);

        return array_values(array_map(fn (string $name) => ['name' => $name, 'income' => Dec::round($sums[$name]['income'] ?? '0'), 'expense' => Dec::round($sums[$name]['expense'] ?? '0')], array_keys($sums)));
    }

    /** @param Collection<int, AccountTitle> $titles */
    private function totals(Collection $titles): array
    {
        $sum = fn (string $class, callable $value) => Dec::round(Dec::add('0', ...$titles
            ->filter(fn (AccountTitle $t) => $t instanceof $class && $t->status !== 'canceled')->map($value)->values()->all()));
        $open = fn (AccountTitle $t) => $t->balance();
        $confirmed = fn (AccountTitle $t) => (string) $t->amount_paid;

        $totals = [
            'income_open' => $sum(AccountReceivable::class, $open),
            'expense_open' => $sum(AccountPayable::class, $open),
            'income_confirmed' => $sum(AccountReceivable::class, $confirmed),
            'expense_confirmed' => $sum(AccountPayable::class, $confirmed),
        ];

        return [
            ...$totals,
            'result' => Dec::round(Dec::sub($totals['income_confirmed'], $totals['expense_confirmed'])),
            'income_total' => Dec::round(Dec::add($totals['income_open'], $totals['income_confirmed'])),
            'expense_total' => Dec::round(Dec::add($totals['expense_open'], $totals['expense_confirmed'])),
        ];
    }

    /**
     * @param  Collection<int, AccountTitle>  $titles
     * @param  callable(AccountTitle): ?string  $name
     */
    private function groups(Collection $titles, callable $name, string $empty): array
    {
        return $titles->groupBy(fn (AccountTitle $t) => $name($t) ?? $empty)->sortKeys()
            ->map(function (Collection $group, string $label) {
                $totals = $this->totals($group);

                return ['name' => $label, 'income' => $totals['income_total'], 'expense' => $totals['expense_total']];
            })->values()->all();
    }
}
