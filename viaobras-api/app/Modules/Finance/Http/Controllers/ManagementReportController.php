<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AccountTransfer;
use App\Models\Budget;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\Project;
use App\Models\ReportLayout;
use App\Modules\Budgets\Services\BudgetAccess;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\FinanceAccess;
use App\Modules\Finance\Services\TaxRetention;
use App\Modules\Projects\Services\ProjectAccess;
use App\Modules\Shared\Exceptions\ApiException;
use App\Modules\Supplies\Services\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Relatórios gerenciais em quadros prontos (título, colunas e linhas): fluxo de caixa, contas em atraso e orçado ×
 * realizado por obra — geral, por empresa, por obra (centro de custo) ou pelos centros de custo cadastrados (rateio).
 */
class ManagementReportController extends Controller
{
    private const MAX_MONTHS = 24;

    private const NO_PROJECT = 'Sem obra (administrativo)';

    public function __construct(private readonly FinanceAccess $access) {}

    /**
     * Realizado pelas baixas e previsto pelo que está em aberto, no mês do vencimento (o vencido entra no mês atual).
     * O saldo das contas só aparece para quem vê a organização inteira e sem recorte por obra.
     */
    public function cashFlow(Request $request): JsonResponse
    {
        $filters = $this->filters($request, [
            'from' => ['required', 'date_format:Y-m'],
            'to' => ['required', 'date_format:Y-m', 'after_or_equal:from'],
        ]);
        $months = $this->months($filters['from'], $filters['to']);

        $current = substr(LocalDay::today(), 0, 7);
        $moves = $this->titles($request, $filters, ['transactions'])->flatMap(function (AccountTitle $title) use ($current) {
            $in = $title instanceof AccountReceivable;
            $keys = $this->keys($title);
            $rows = $title->transactions->map(fn (FinancialTransaction $t) => [
                ...$keys, 'kind' => $in ? 'in' : 'out', 'month' => $t->occurred_on->format('Y-m'),
                'value' => $t->kind === 'reversal' ? Dec::sub('0', (string) $t->amount) : (string) $t->amount,
            ])->all();
            if (in_array($title->status, AccountTitle::OPEN_STATUSES, true)) {
                $rows[] = [...$keys, 'kind' => $in ? 'forecast_in' : 'forecast_out', 'value' => $title->balance(),
                    'month' => max($title->due_date->format('Y-m'), $current)];
            }

            return $rows;
        });

        $view = $filters['view'] ?? 'general';
        $moves = $this->perCostCenter($moves, $view);
        $showBalance = $this->access->seesWholeOrganization($request->user()) && empty($filters['project_uuid']);
        $columns = [...array_map(fn (string $m) => substr($m, 5).'/'.substr($m, 0, 4), $months), 'Total'];

        $table = function (string $title, Collection $rows, ?string $initial) use ($months, $columns) {
            $kinds = ['in' => 'Entradas realizadas', 'out' => 'Saídas realizadas', 'forecast_in' => 'Entradas previstas (a receber)', 'forecast_out' => 'Saídas previstas (a pagar)'];
            $values = [];
            $lines = [];
            foreach ($kinds as $kind => $label) {
                $values[$kind] = array_map(fn (string $m) => $this->sum($rows->where('kind', $kind)->where('month', $m)->pluck('value')), $months);
                $lines[] = $this->row($label, [...$values[$kind], $this->sum(collect($values[$kind]))]);
            }
            $net = array_map(fn (int $i) => Dec::round(Dec::sub(Dec::add($values['in'][$i], $values['forecast_in'][$i]),
                Dec::add($values['out'][$i], $values['forecast_out'][$i]))), array_keys($months));

            if ($initial === null) {
                $lines[] = $this->row('Entradas menos saídas', [...$net, $this->sum(collect($net))], true);
            } else {
                $opening = [];
                $closing = [];
                $balance = $initial;
                foreach ($net as $value) {
                    $opening[] = $balance;
                    $balance = Dec::round(Dec::add($balance, $value));
                    $closing[] = $balance;
                }
                array_unshift($lines, $this->row('Saldo inicial', [...$opening, $initial], true));
                $lines[] = $this->row('Saldo final', [...$closing, $balance], true);
            }

            return ['title' => $title, 'columns' => $columns, 'rows' => $lines];
        };

        $tables = [];
        if ($view !== 'general') {
            foreach ($moves->groupBy($view)->sortKeys() as $name => $rows) {
                // conta financeira é de uma empresa; obra não tem saldo
                $opening = $view === 'company' && $showBalance ? $this->openingBalance($rows->first()['company_id'], $months[0]) : null;
                $tables[] = $table($name, $rows, $opening);
            }
        }
        $companyId = empty($filters['company_uuid']) ? null : (int) Company::query()->where('uuid', $filters['company_uuid'])->value('id');
        $tables[] = $table($view === 'general' ? 'Fluxo de caixa geral' : 'Total geral', $moves, $showBalance ? $this->openingBalance($companyId, $months[0]) : null);

        return response()->json(['data' => ['tables' => $moves->isEmpty() ? [] : $tables]]);
    }

    /** O que está vencido e não foi baixado, por quem deve ou recebe, em faixas de atraso. */
    public function overdue(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $today = CarbonImmutable::parse(LocalDay::today());
        $rows = $this->titles($request, $filters, ['party', 'employee'], onlyOverdue: true)->map(function (AccountTitle $title) use ($today) {
            $days = (int) CarbonImmutable::parse($title->due_date->toDateString())->diffInDays($today, true);
            $party = $title->party ?? ($title instanceof AccountPayable ? $title->employee : null);

            return [
                ...$this->keys($title),
                'side' => $title instanceof AccountPayable ? 'A pagar' : 'A receber',
                'party' => $party?->name ?? $party?->trade_name ?? $party?->legal_name ?? 'Sem favorecido',
                'band' => $days <= 30 ? 0 : ($days <= 60 ? 1 : 2),
                'value' => $title->balance(),
            ];
        });

        $view = $filters['view'] ?? 'general';
        $rows = $this->perCostCenter($rows, $view);
        $groups = $view === 'general' ? collect(['Geral' => $rows]) : $rows->groupBy($view)->sortKeys();
        $line = fn (string $label, Collection $list, bool $strong = false) => $this->row($label, [
            ...array_map(fn (int $band) => $this->sum($list->where('band', $band)->pluck('value')), [0, 1, 2]),
            $this->sum($list->pluck('value')),
        ], $strong);

        $tables = [];
        foreach ($groups as $name => $group) {
            foreach ($group->groupBy('side')->sortKeys() as $side => $list) {
                $tables[] = [
                    'title' => "{$side} — {$name}",
                    'columns' => ['1 a 30 dias', '31 a 60 dias', 'Mais de 60 dias', 'Total'],
                    'rows' => [
                        ...$list->groupBy('party')->sortKeys()->map(fn (Collection $items, string $party) => $line($party, $items))->values()->all(),
                        $line('Total', $list, true),
                    ],
                ];
            }
        }

        return response()->json(['data' => ['tables' => $tables]]);
    }

    /**
     * Custo do orçamento aprovado de cada obra contra as contas a pagar dela (todo o período). Exige `budgets.view`.
     * Na visão por obra, cada uma traz também o gasto por categoria.
     */
    public function budget(Request $request, ProjectAccess $projects, BudgetAccess $budgets): JsonResponse
    {
        if (! $request->user()->can('budgets.view')) {
            throw ApiException::forbidden('forbidden', 'Este relatório também exige permissão para ver orçamentos.');
        }
        $filters = $this->filters($request);

        $costs = $this->titles($request, $filters, ['category'])
            ->filter(fn (AccountTitle $t) => $t instanceof AccountPayable && $t->project_id !== null)
            ->groupBy('project_id');
        $planned = $budgets->visible(Budget::query(), $request->user())->whereNotNull('project_id')->with('versions')->get()
            ->groupBy('project_id')
            ->map(function (Collection $list) {
                $totals = $list->flatMap->versions->where('status', 'approved')
                    ->map(fn ($v) => $v->totals_snapshot['total_cost'] ?? null)->filter(fn ($v) => $v !== null);

                return $totals->isEmpty() ? null : $this->sum($totals);
            })->filter(fn ($total) => $total !== null);

        $query = $this->access->projectsFor($request->user())->with('company')->orderBy('name');
        if (! empty($filters['company_uuid'])) {
            $query->where('company_id', Company::query()->where('uuid', $filters['company_uuid'])->value('id') ?? 0);
        }
        if (! empty($filters['project_uuid'])) {
            $query->where('uuid', $filters['project_uuid']);
        }
        // só obras com orçamento aprovado ou com gasto
        $list = $query->get()->filter(fn (Project $p) => $planned->has($p->id) || $costs->has($p->id))->values();

        $spent = fn (Collection $titles) => $this->sum($titles->map(fn (AccountTitle $t) => Dec::add($t->balance(), (string) $t->amount_paid)));
        $paid = fn (Collection $titles) => $this->sum($titles->map(fn (AccountTitle $t) => (string) $t->amount_paid));
        $line = function (string $label, ?string $budget, Collection $titles, bool $strong = false) use ($spent, $paid) {
            $total = $spent($titles);
            $used = $budget === null || Dec::cmp($budget, '0') === 0 ? null : number_format((float) $total / (float) $budget * 100, 1, ',', '').'%';

            return $this->row($label, [$budget, $total, $paid($titles), $budget === null ? null : Dec::round(Dec::sub($budget, $total)), $used], $strong);
        };
        $summary = function (string $title, Collection $group) use ($planned, $costs, $line) {
            $rows = $group->map(fn (Project $p) => $line($p->name, $planned->get($p->id), $costs->get($p->id, collect())))->values()->all();
            // o total compara só obras que têm orçamento, para o saldo fazer sentido
            $budgeted = $group->filter(fn (Project $p) => $planned->has($p->id));
            if ($budgeted->isNotEmpty()) {
                $rows[] = $line('Total das obras com orçamento', $this->sum($budgeted->map(fn (Project $p) => $planned->get($p->id))),
                    $budgeted->flatMap(fn (Project $p) => $costs->get($p->id, collect())), true);
            }

            return ['title' => $title, 'columns' => ['Orçado (custo)', 'Realizado', 'Já pago', 'Saldo do orçamento', '% usado'], 'rows' => $rows];
        };

        $view = $filters['view'] ?? 'general';
        $tables = [];
        if ($view === 'company') {
            foreach ($list->groupBy(fn (Project $p) => $p->company->trade_name ?: $p->company->legal_name)->sortKeys() as $name => $group) {
                $tables[] = $summary($name, $group);
            }
        } elseif ($list->isNotEmpty()) {
            $tables[] = $summary('Orçado × realizado', $list);
        }
        if ($view === 'project') {
            foreach ($list as $project) {
                $byCategory = $costs->get($project->id, collect())->groupBy(fn (AccountTitle $t) => $t->category?->name ?? 'Sem categoria')->sortKeys();
                if ($byCategory->isEmpty()) {
                    continue;
                }
                $tables[] = [
                    'title' => "{$project->name} — gasto por categoria",
                    'columns' => ['Realizado', 'Já pago'],
                    'rows' => $byCategory->map(fn (Collection $items, string $category) => $this->row($category, [$spent($items), $paid($items)]))->values()->all(),
                ];
            }
        }

        return response()->json(['data' => ['tables' => $tables]]);
    }

    /** Dia e semana geram muitas colunas: o período precisa ser curto. */
    private const MAX_COLUMNS = 62;

    /**
     * Relatório montado pela organização, só com o que foi confirmado. A data é a competência (emissão), o vencimento ou a confirmação (cada baixa). O que tiver valor e não estiver em nenhum grupo aparece
     * no fim, em "Fora do relatório", para nenhum número sumir sem aviso.
     */
    public function custom(Request $request): JsonResponse
    {
        $filters = $this->filters($request, [
            'layout' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m'],
            'to' => ['required', 'date_format:Y-m', 'after_or_equal:from'],
            'group_by' => ['nullable', Rule::in(['day', 'week', 'month', 'quarter', 'year'])],
            'date_by' => ['nullable', Rule::in(['competence', 'due', 'confirmation'])],
            'account_uuid' => ['nullable', 'uuid'],
        ]);
        $layout = ReportLayout::query()->where('uuid', $filters['layout'])->firstOrFail();
        $months = $this->months($filters['from'], $filters['to']);

        $categories = FinancialCategory::query()->get(['id', 'parent_id', 'uuid', 'name', 'kind'])->keyBy('uuid');
        $groupBy = $filters['group_by'] ?? 'month';
        $period = fn (string $date) => match ($groupBy) {
            'day' => CarbonImmutable::parse($date)->format('d/m/Y'),
            'week' => 'Sem. '.CarbonImmutable::parse($date)->startOfWeek()->format('d/m/y'),
            'quarter' => (int) ceil((int) substr($date, 5, 2) / 3).'º tri/'.substr($date, 0, 4),
            'year' => substr($date, 0, 4),
            default => substr($date, 5, 2).'/'.substr($date, 0, 4),
        };
        $periods = [];
        $end = CarbonImmutable::createFromFormat('!Y-m', $filters['to'])->endOfMonth();
        for ($day = CarbonImmutable::createFromFormat('!Y-m', $filters['from']); $day <= $end; $day = $day->addDay()) {
            $periods[$period($day->toDateString())] = true;
        }
        if (count($periods) > self::MAX_COLUMNS) {
            throw ValidationException::withMessages(['to' => 'Para ver por dia ou semana, escolha um período menor.']);
        }
        $periods = array_map(strval(...), array_keys($periods));

        $dateBy = $filters['date_by'] ?? 'competence';
        $accountId = empty($filters['account_uuid']) ? null : (int) FinancialAccount::query()->where('uuid', $filters['account_uuid'])->value('id');
        $entries = $this->titles($request, $filters, ['category', 'transactions'])
            ->flatMap(fn (AccountTitle $t) => $this->datedEntries($t, $layout, $dateBy, $accountId))
            ->filter(fn (array $e) => in_array(substr($e['date'], 0, 7), $months, true))
            ->map(fn (array $e) => [...$e, 'month' => $period($e['date'])])
            ->values();

        $view = $filters['view'] ?? 'general';
        $entries = $this->perCostCenter($entries, $view);
        $table = fn (string $title, Collection $list) => ['title' => $title, 'columns' => [...$periods, 'Total'], 'show_zero' => true,
            'rows' => $this->layoutRows($layout->structure, $list, $periods, $categories)];

        $tables = [];
        if ($view !== 'general') {
            foreach ($entries->groupBy($view)->sortKeys() as $name => $list) {
                $tables[] = $table($name, $list);
            }
        }
        $tables[] = $table($view === 'general' ? $layout->name : "{$layout->name} — total geral", $entries);

        return response()->json(['data' => ['tables' => $tables]]);
    }

    /**
     * Só a parte confirmada (baixada) do lançamento, na data escolhida; com conta bancária, só o que foi baixado nela.
     * Categoria e impostos entram na mesma proporção.
     *
     * @return list<array<string, string>>
     */
    private function datedEntries(AccountTitle $title, ReportLayout $layout, string $dateBy, ?int $accountId): array
    {
        $moves = $title->transactions->when($accountId !== null, fn ($list) => $list->where('account_id', $accountId));
        $net = (float) Dec::add($title->balance(), (string) $title->amount_paid);
        if ($moves->isEmpty() || $net <= 0) {
            return [];
        }
        $entries = $this->layoutEntries($title, $layout);
        // estorno entra negativo
        $signed = fn (FinancialTransaction $t) => ($t->kind === 'reversal' ? -1 : 1) * (float) $t->amount;
        $share = fn (float $paid, string $date) => array_map(
            fn (array $e) => [...$e, 'value' => number_format((float) $e['value'] * $paid / $net, 2, '.', ''), 'date' => $date], $entries);

        if ($dateBy === 'confirmation') {
            return $moves->flatMap(fn (FinancialTransaction $t) => $share($signed($t), $t->occurred_on->toDateString()))->values()->all();
        }
        $paid = (float) $moves->sum($signed);

        return $paid === 0.0 ? [] : $share($paid, ($dateBy === 'due' ? $title->due_date : $title->issue_date)->toDateString());
    }

    /**
     * Um lançamento vira o valor da categoria e os impostos dele, já com sinal (receita +, despesa e imposto −).
     *
     * @return list<array<string, string>>
     */
    private function layoutEntries(AccountTitle $title, ReportLayout $layout): array
    {
        $income = $title instanceof AccountReceivable;
        $net = Dec::add($title->balance(), (string) $title->amount_paid);
        $gross = Dec::add($net, (string) $title->retention_total);
        $detail = ($income ? $layout->income_tax : $layout->expense_tax) === 'detail';
        // receita detalhada mostra o bruto; despesa detalhada mostra o líquido pago, com o retido à parte
        $value = ($income ? ($detail ? $gross : $net) : ($detail ? $net : $gross));

        $base = $this->keys($title);
        $entries = [[
            ...$base,
            'key' => 'category:'.($title->category?->uuid ?? ''),
            'label' => $title->category?->name ?? 'Sem categoria',
            'value' => $income ? $value : Dec::sub('0', $value),
        ]];
        foreach ($title->taxes ?? [] as $tax) {
            // retido: só quando detalhado; a pagar: só o imposto sobre o que a empresa fatura
            if ($tax['retain'] ? ! $detail : ! $income) {
                continue;
            }
            $entries[] = [
                ...$base,
                'key' => ($tax['retain'] ? 'retained:' : 'due:').$tax['key'],
                'label' => TaxRetention::LABELS[$tax['key']].($tax['retain'] ? ' (retido)' : ' (a pagar)'),
                'value' => Dec::sub('0', (string) $tax['value']),
            ];
        }

        return $entries;
    }

    /**
     * Cada grupo mostra seus itens (+ ou −) e fecha com o total "(=)"; a linha de resultado soma tudo o que veio antes.
     *
     * @param  list<array<string, mixed>>  $structure
     * @param  Collection<int, array<string, string>>  $entries
     * @param  list<string>  $periods
     * @param  Collection<string, FinancialCategory>  $categories
     * @return list<array<string, mixed>>
     */
    private function layoutRows(array $structure, Collection $entries, array $periods, Collection $categories): array
    {
        // subcategoria que não está em grupo nenhum soma na categoria acima que estiver
        $assigned = collect($structure)->flatMap(fn (array $g) => [$g, ...$g['children'] ?? []])->flatMap(fn (array $n) => $n['categories'])->flip();
        $byId = $categories->keyBy('id');
        $entries = $entries->map(function (array $e) use ($assigned, $categories, $byId) {
            if (! str_starts_with($e['key'], 'category:')) {
                return $e;
            }
            for ($c = $categories->get(substr($e['key'], 9)); $c !== null; $c = $byId->get($c->parent_id)) {
                if ($assigned->has($c->uuid)) {
                    return [...$e, 'key' => "category:{$c->uuid}"];
                }
            }

            return $e;
        });

        $used = [];
        $line = function (string $label, Collection $list, bool $total = false, int $indent = 0) use ($periods) {
            $values = array_map(fn (string $p) => $this->sum($list->where('month', $p)->pluck('value')), $periods);

            return [...$this->row($label, [...$values, $this->sum($list->pluck('value'))], $total), 'indent' => $indent];
        };
        $keys = fn (array $node) => [
            ...array_map(fn (string $uuid) => "category:{$uuid}", $node['categories']),
            ...$node['taxes'],
        ];
        $items = function (array $node, int $indent) use ($entries, $line, $categories, &$used) {
            $rows = [];
            foreach ($node['categories'] as $uuid) {
                $used[] = "category:{$uuid}";
                $category = $categories->get($uuid);
                $sign = $category?->kind === 'income' ? '(+)' : '(-)';
                $rows[] = $line("{$sign} ".($category?->name ?? 'Categoria'), $entries->where('key', "category:{$uuid}"), false, $indent);
            }
            foreach ($node['taxes'] as $key) {
                $used[] = $key;
                [$type, $tax] = explode(':', $key);
                $rows[] = $line(TaxRetention::LABELS[$tax].($type === 'retained' ? ' (Retido)' : ' (A pagar)'), $entries->where('key', $key), false, $indent);
            }

            return $rows;
        };

        $rows = [];
        $accumulated = collect();
        foreach ($structure as $group) {
            if ($group['kind'] === 'result') {
                $rows[] = $line("(=) {$group['name']}", $accumulated, true);

                continue;
            }
            $own = $keys($group);
            array_push($rows, ...$items($group, 1));
            foreach ($group['children'] as $child) {
                array_push($own, ...$keys($child));
                array_push($rows, ...$items($child, 2));
                $rows[] = $line("(=) {$child['name']}", $entries->whereIn('key', $keys($child)), false, 1);
            }
            $total = $entries->whereIn('key', $own);
            $accumulated = $accumulated->concat($total);
            $rows[] = $line("(=) {$group['name']}", $total, true);
        }

        $outside = $entries->whereNotIn('key', $used);
        if ($outside->isNotEmpty()) {
            foreach ($outside->groupBy('label')->sortKeys() as $label => $list) {
                $rows[] = $line($label, $list, false, 1);
            }
            $rows[] = $line('Fora do relatório (inclua nos grupos)', $outside, true);
        }

        return $rows;
    }

    /** @return list<string> */
    private function months(string $from, string $to): array
    {
        $months = [];
        for ($month = CarbonImmutable::createFromFormat('!Y-m', $from); $month->format('Y-m') <= $to; $month = $month->addMonth()) {
            if (count($months) === self::MAX_MONTHS) {
                throw ValidationException::withMessages(['to' => 'Escolha no máximo '.self::MAX_MONTHS.' meses.']);
            }
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private function filters(Request $request, array $rules = []): array
    {
        return $request->validate([
            ...$rules,
            'view' => ['nullable', Rule::in(['general', 'company', 'project', 'cost_center'])],
            'company_uuid' => ['nullable', 'uuid'],
            'project_uuid' => ['nullable', 'string', 'max:40'],
        ], attributes: ['from' => 'mês inicial', 'to' => 'mês final']);
    }

    /**
     * Lançamentos visíveis e não cancelados, a pagar e a receber, no recorte de empresa e obra.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $relations  `employee` só existe nas contas a pagar
     * @return Collection<int, AccountTitle>
     */
    private function titles(Request $request, array $filters, array $relations, bool $onlyOverdue = false): Collection
    {
        return collect([AccountPayable::class, AccountReceivable::class])->flatMap(function (string $model) use ($request, $filters, $relations, $onlyOverdue) {
            $with = array_values(array_filter($relations, fn (string $r) => $r !== 'employee' || $model === AccountPayable::class));
            $query = $this->access->visible($model::query(), $request->user())->where('status', '<>', 'canceled')->with(['company', 'project', 'allocations.costCenter', ...$with]);
            if ($onlyOverdue) {
                $query->overdue();
            }
            if (! empty($filters['company_uuid'])) {
                $query->where('company_id', Company::query()->where('uuid', $filters['company_uuid'])->value('id') ?? 0);
            }
            if (($filters['project_uuid'] ?? null) === 'none') {
                $query->whereNull('project_id');
            } elseif (! empty($filters['project_uuid'])) {
                $query->where('project_id', Project::query()->where('uuid', $filters['project_uuid'])->value('id') ?? 0);
            }

            return $query->get()->all();
        })->values();
    }

    /** @return array{company: string, company_id: int, project: string} */
    private function keys(AccountTitle $title): array
    {
        return [
            'company' => $title->company->trade_name ?: $title->company->legal_name,
            'company_id' => (int) $title->company_id,
            'project' => $title->project?->name ?? self::NO_PROJECT,
            'cc' => $title->relationLoaded('allocations')
                ? $title->allocations->map(fn ($l) => ['label' => $l->costCenter ? "{$l->costCenter->code} — {$l->costCenter->name}" : "#{$l->cost_center_id}", 'percent' => (string) $l->percent])->all()
                : [],
        ];
    }

    /**
     * Na visão por centro de custo, cada linha vira uma por centro do rateio do lançamento (o último fica com os centavos
     * que sobrarem); sem rateio, vai para "Sem centro de custo". Nas outras visões, devolve as linhas como estão.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function perCostCenter(Collection $rows, string $view): Collection
    {
        if ($view !== 'cost_center') {
            return $rows;
        }

        return $rows->flatMap(function (array $row) {
            $lines = $row['cc'] ?? [];
            if ($lines === []) {
                return [[...$row, 'cost_center' => 'Sem centro de custo']];
            }
            $given = '0';
            $out = [];
            foreach ($lines as $i => $line) {
                $part = $i === count($lines) - 1 ? Dec::round(Dec::sub((string) $row['value'], $given))
                    : Dec::round(Dec::div(Dec::mul((string) $row['value'], $line['percent']), '100'));
                $given = Dec::add($given, $part);
                $out[] = [...$row, 'cost_center' => $line['label'], 'value' => $part];
            }

            return $out;
        })->values();
    }

    /** Saldo das contas no começo do mês: saldos iniciais + movimentações anteriores. */
    private function openingBalance(?int $companyId, string $month): string
    {
        $accounts = FinancialAccount::query()->when($companyId !== null, fn (Builder $q) => $q->where('company_id', $companyId))->get(['id', 'opening_balance']);
        $moved = FinancialTransaction::query()->whereIn('account_id', $accounts->pluck('id'))->whereDate('occurred_on', '<', "{$month}-01")
            ->get(['direction', 'amount']);

        $transfers = AccountTransfer::query()->active()->whereDate('occurred_on', '<', "{$month}-01")
            ->where(fn (Builder $q) => $q->whereIn('from_account_id', $accounts->pluck('id'))->orWhereIn('to_account_id', $accounts->pluck('id')))
            ->get(['from_account_id', 'to_account_id', 'amount']);
        $ids = $accounts->pluck('id')->all();

        return $this->sum($accounts->map(fn (FinancialAccount $a) => (string) $a->opening_balance)->toBase()
            ->concat($moved->map(fn (FinancialTransaction $t) => $t->direction === 'in' ? (string) $t->amount : Dec::sub('0', (string) $t->amount))->toBase())
            ->concat($transfers->flatMap(fn (AccountTransfer $t) => [
                in_array($t->to_account_id, $ids, true) ? (string) $t->amount : '0',
                in_array($t->from_account_id, $ids, true) ? Dec::sub('0', (string) $t->amount) : '0',
            ])->toBase()));
    }

    private function sum(Collection $values): string
    {
        return Dec::round(Dec::add('0', ...$values->values()->all()));
    }

    /**
     * @param  list<?string>  $cells
     * @return array{label: string, cells: list<?string>, strong: bool}
     */
    private function row(string $label, array $cells, bool $strong = false): array
    {
        return ['label' => $label, 'cells' => $cells, 'strong' => $strong];
    }
}
