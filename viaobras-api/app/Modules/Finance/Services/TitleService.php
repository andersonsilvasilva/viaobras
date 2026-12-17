<?php

namespace App\Modules\Finance\Services;

use App\Models\AccountPayable;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\FinancialCategory;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Audit\AuditEvent;
use App\Modules\Audit\AuditLogger;
use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Registry\Services\RegistryService;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lançamento, edição e cancelamento de títulos (Fase 8A, D-F04/D-F05). Quem pode é decidido por quem chama; aqui ficam
 * as regras do dado: obra e contrato coerentes com a empresa e a parte, categoria do tipo certo, parcelas que somam o
 * total, título movimentado quase imutável e cancelamento só sem valor pago.
 */
final class TitleService
{
    /** Campos que continuam editáveis depois da primeira movimentação (D-F05). */
    private const AFTER_MOVEMENT = ['due_date', 'category_id', 'document_number', 'notes', 'boleto_line', 'pix_code'];

    public function __construct(
        private readonly RegistryService $registry,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly TaxRetention $retention,
        private readonly Stages $stages,
        private readonly CostCenterAllocation $allocations,
    ) {}

    /**
     * Cria o título em N parcelas mensais: o valor informado é o TOTAL; os centavos que sobram vão para a última.
     *
     * @param  class-string<AccountTitle>  $model
     * @param  array<string, mixed>  $data
     * @param  list<array{cost_center_id: int, percent: string}>|null  $allocations  o mesmo rateio vale para cada parcela
     * @return list<AccountTitle>
     */
    public function create(string $model, array $data, int $installments, User $actor, ?array $allocations = null): array
    {
        $this->assertCoherent($model, $data);
        $total = (string) $data['amount'];
        $share = bcdiv($total, (string) $installments, 2);
        if (bccomp($share, '0', 2) !== 1) {
            throw new DomainRuleException('O valor é pequeno demais para essa quantidade de parcelas.');
        }
        $last = bcsub($total, bcmul($share, (string) ($installments - 1), 2), 2);
        $firstDue = CarbonImmutable::parse($data['due_date']);

        return DB::transaction(function () use ($model, $data, $installments, $actor, $share, $last, $firstDue, $allocations) {
            $group = (string) Str::uuid();
            $titles = [];
            for ($number = 1; $number <= $installments; $number++) {
                $amount = $number === $installments ? $last : $share;
                $title = new $model;
                $title->forceFill([
                    'installment_group' => $group, 'installment_number' => $number,
                    'installments_total' => $installments, 'created_by' => $actor->getKey(),
                ]);
                $titles[] = $this->registry->create($title, [
                    ...$data,
                    'issue_date' => $data['issue_date'] ?? LocalDay::today(),
                    'amount' => $amount,
                    ...$this->retention->calculate($data['taxes'] ?? null, $amount),
                    'due_date' => $firstDue->addMonthsNoOverflow($number - 1)->toDateString(),
                ], $actor);
                if (! empty($allocations)) {
                    $this->allocations->replace($titles[array_key_last($titles)], $allocations, $actor, audited: false);
                }
            }

            return $titles;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(AccountTitle $title, array $data, User $actor): AccountTitle
    {
        return DB::transaction(function () use ($title, $data, $actor) {
            $title = $this->lock($title);
            if ($title->status === 'canceled') {
                throw new DomainRuleException('Título cancelado não pode ser alterado.');
            }
            if (array_key_exists('taxes', $data) || array_key_exists('amount', $data)) {
                $data = [...$data, ...$this->retention->calculate(array_key_exists('taxes', $data) ? $data['taxes'] : $title->taxes, (string) ($data['amount'] ?? $title->amount))];
            }
            if ($title->transactions()->exists()) {
                $title->fill($data);
                $blocked = array_diff(array_keys($title->getDirty()), self::AFTER_MOVEMENT);
                if ($blocked !== []) {
                    throw new DomainRuleException('Este título já tem movimentação: só é possível mudar vencimento, categoria, documento e observações.');
                }
                $title->discardChanges();
            }
            $this->assertCoherent($title::class, [...$title->only([
                'company_id', 'project_id', 'contract_id', 'category_id', 'supplier_id', 'customer_id', 'budget_group_id', 'schedule_task_id',
            ]), ...$data]);

            $this->registry->update($title, $data, $actor);

            return $title->refresh();
        });
    }

    public function cancel(AccountTitle $title, string $reason, User $actor): AccountTitle
    {
        return DB::transaction(function () use ($title, $reason, $actor) {
            $title = $this->lock($title);
            if ($title->status === 'canceled') {
                throw new DomainRuleException('Este título já está cancelado.');
            }
            if (bccomp((string) $title->amount_paid, '0', 2) !== 0 || $title->status === 'paid') {
                throw new DomainRuleException('Título com valor baixado não pode ser cancelado: estorne as baixas antes.');
            }
            // estornado por inteiro: os acréscimos voltaram a zero junto com a baixa
            $title->forceFill([
                'status' => 'canceled', 'cancel_reason' => $reason, 'canceled_by' => $actor->getKey(), 'canceled_at' => now(),
            ])->save();
            $this->audit->record(AuditEvent::FINANCE_TITLE_CANCELED, tenantId: $this->context->idOrFail(), userId: $actor->getKey(),
                entityType: $title->getMorphClass(), entityId: $title->getKey(), metadata: ['reason' => $reason]);

            return $title->refresh();
        });
    }

    private function lock(AccountTitle $title): AccountTitle
    {
        return $title::query()->whereKey($title->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  class-string<AccountTitle>  $model
     * @param  array<string, mixed>  $data
     */
    private function assertCoherent(string $model, array $data): void
    {
        $payable = $model === AccountPayable::class;
        $projectId = $data['project_id'] ?? null;

        $party = $payable
            ? Supplier::query()->find($data['supplier_id'] ?? 0)
            : Customer::query()->find($data['customer_id'] ?? 0);
        if ($party !== null && (int) $party->company_id !== (int) $data['company_id']) {
            throw new DomainRuleException($payable ? 'O fornecedor não é desta empresa.' : 'O cliente não é desta empresa.');
        }

        if ($projectId !== null && (int) Project::query()->whereKey($projectId)->value('company_id') !== (int) $data['company_id']) {
            throw new DomainRuleException('A obra escolhida não é desta empresa.');
        }

        foreach (['budget_group_id', 'schedule_task_id'] as $column) {
            if (($data[$column] ?? null) !== null && ($projectId === null || ! $this->stages->belongs($column, (int) $data[$column], (int) $projectId))) {
                throw new DomainRuleException('A etapa escolhida não é desta obra.');
            }
        }

        if (($data['contract_id'] ?? null) !== null) {
            $contract = Contract::query()->findOrFail($data['contract_id']);
            $partyColumn = $payable ? 'supplier_id' : 'customer_id';
            if ($contract->kind !== ($payable ? 'supplier' : 'customer') || (int) $contract->project_id !== (int) $projectId
                || (int) $contract->{$partyColumn} !== (int) $data[$partyColumn]) {
                throw new DomainRuleException($payable
                    ? 'O contrato precisa ser de fornecedor, desta obra e deste fornecedor.'
                    : 'O contrato precisa ser de cliente, desta obra e deste cliente.');
            }
        }

        if (($data['category_id'] ?? null) !== null
            && FinancialCategory::query()->whereKey($data['category_id'])->value('kind') !== ($payable ? 'expense' : 'income')) {
            throw new DomainRuleException($payable ? 'Escolha uma categoria de despesa.' : 'Escolha uma categoria de receita.');
        }
    }
}
