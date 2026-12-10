<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Company;
use App\Models\Project;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Finance\Services\FinanceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Relatórios gerenciais. Resultado: receitas e despesas por categoria, mês a mês — geral, por empresa ou por centro de
 * custo (obra). Só entra o que foi confirmado (baixado). Competência = no mês da data de emissão; caixa = no mês
 * de cada baixa, estorno abatendo o lado original. Cancelados ficam de fora. O que não é de obra aparece separado, sem rateio.
 */
class ReportController extends Controller
{
    private const MAX_MONTHS = 24;

    private const NO_PROJECT = 'Sem obra (administrativo)';

    public function __construct(private readonly FinanceAccess $access) {}

    public function result(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m'],
            'to' => ['required', 'date_format:Y-m', 'after_or_equal:from'],
            'basis' => ['nullable', Rule::in(['competence', 'cash'])],
            'view' => ['nullable', Rule::in(['general', 'company', 'project'])],
            'company_uuid' => ['nullable', 'uuid'],
            'project_uuid' => ['nullable', 'string', 'max:40'],
        ], attributes: ['from' => 'mês inicial', 'to' => 'mês final']);

        $first = CarbonImmutable::createFromFormat('!Y-m', $filters['from']);
        $months = [];
        for ($month = $first; $month->format('Y-m') <= $filters['to']; $month = $month->addMonth()) {
            if (count($months) === self::MAX_MONTHS) {
                throw ValidationException::withMessages(['to' => 'Escolha no máximo '.self::MAX_MONTHS.' meses.']);
            }
            $months[] = $month->format('Y-m');
        }

        $basis = $filters['basis'] ?? 'competence';
        $entries = $this->entries(AccountPayable::class, $request, $filters, $basis)
            ->concat($this->entries(AccountReceivable::class, $request, $filters, $basis))
            ->filter(fn (array $e) => in_array($e['month'], $months, true))
            ->values();

        $view = $filters['view'] ?? 'general';
        $groups = $view === 'general' ? [] : $entries->groupBy($view)->sortKeys()
            ->map(fn (Collection $group, string $name) => $this->block($name, $group, $months))->values()->all();

        return response()->json(['data' => [
            'months' => $months,
            'total' => $this->block('Geral', $entries, $months),
            'groups' => $groups,
        ]]);
    }

    /**
     * @param  class-string<AccountTitle>  $model
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array{side: string, month: string, value: string, category: string, company: string, project: string}>
     */
    private function entries(string $model, Request $request, array $filters, string $basis): Collection
    {
        $query = $this->access->visible($model::query(), $request->user())
            ->where('status', '<>', 'canceled')
            ->with(['category', 'company', 'project', ...($basis === 'cash' ? ['transactions'] : [])]);

        if (! empty($filters['company_uuid'])) {
            $query->where('company_id', Company::query()->where('uuid', $filters['company_uuid'])->value('id') ?? 0);
        }
        if (($filters['project_uuid'] ?? null) === 'none') {
            $query->whereNull('project_id');
        } elseif (! empty($filters['project_uuid'])) {
            $query->where('project_id', Project::query()->where('uuid', $filters['project_uuid'])->value('id') ?? 0);
        }

        $side = $model === AccountPayable::class ? 'expense' : 'income';

        return $query->get()->toBase()->flatMap(function (AccountTitle $title) use ($side, $basis) {
            $row = [
                'side' => $side,
                'category' => $title->category?->name ?? 'Sem categoria',
                'company' => $title->company->trade_name ?: $title->company->legal_name,
                'project' => $title->project?->name ?? self::NO_PROJECT,
            ];
            if ($basis === 'competence') {
                $confirmed = (string) $title->amount_paid;

                return (float) $confirmed === 0.0 ? [] : [[...$row, 'month' => $title->issue_date->format('Y-m'), 'value' => $confirmed]];
            }

            return $title->transactions->map(fn ($t) => [
                ...$row,
                'month' => $t->occurred_on->format('Y-m'),
                'value' => $t->kind === 'reversal' ? Dec::sub('0', (string) $t->amount) : (string) $t->amount,
            ])->all();
        });
    }

    /**
     * @param  Collection<int, array<string, string>>  $entries
     * @param  list<string>  $months
     * @return array<string, mixed>
     */
    private function block(string $name, Collection $entries, array $months): array
    {
        $line = function (string $label, Collection $rows) use ($months) {
            $byMonth = $rows->groupBy('month');
            $sum = fn (Collection $list) => Dec::round(Dec::add('0', ...$list->pluck('value')->all()));

            return ['name' => $label, 'values' => array_map(fn (string $m) => $sum($byMonth->get($m, collect())), $months), 'total' => $sum($rows)];
        };
        $categories = fn (Collection $rows) => $rows->groupBy('category')->sortKeys()
            ->map(fn (Collection $list, string $category) => $line($category, $list))->values()->all();

        $income = $entries->where('side', 'income');
        $expense = $entries->where('side', 'expense');
        $signed = $entries->map(fn (array $e) => [...$e, 'value' => $e['side'] === 'expense' ? Dec::sub('0', $e['value']) : $e['value']]);

        return [
            'name' => $name,
            'income' => $categories($income),
            'expense' => $categories($expense),
            'income_total' => $line('Receitas', $income),
            'expense_total' => $line('Despesas', $expense),
            'result' => $line('Resultado', $signed),
        ];
    }
}
