<?php

namespace App\Modules\Finance\Models;

use App\Models\Company;
use App\Models\Contract;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\Project;
use App\Models\TitleAllocation;
use App\Modules\Budgets\Support\Dec;
use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Supplies\Services\LocalDay;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Título financeiro (Fase 8A): base de contas a pagar e a receber. Totais pagos e situação são gravados pelo
 * SettlementService; cancelamento pelo TitleService (não preenchíveis). Nunca se exclui.
 */
abstract class AccountTitle extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const STATUSES = ['open', 'partial', 'paid', 'canceled'];

    public const OPEN_STATUSES = ['open', 'partial'];

    protected $fillable = [
        'company_id', 'supplier_id', 'employee_id', 'hr_payment_id', 'customer_id', 'project_id', 'contract_id', 'category_id', 'budget_group_id', 'schedule_task_id', 'description', 'document_number',
        'issue_date', 'due_date', 'amount', 'notes', 'taxes', 'retention_total', 'boleto_line', 'pix_code',
    ];

    protected $attributes = ['status' => 'open', 'interest' => '0.00', 'penalty' => '0.00', 'discount' => '0.00', 'amount_paid' => '0.00', 'retention_total' => '0.00'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'interest' => 'decimal:2', 'penalty' => 'decimal:2', 'discount' => 'decimal:2', 'amount_paid' => 'decimal:2',
            'retention_total' => 'decimal:2', 'taxes' => 'array',
            'issue_date' => 'date', 'due_date' => 'date', 'canceled_at' => 'datetime',
            'installment_number' => 'integer', 'installments_total' => 'integer',
        ];
    }

    /** Coluna em financial_transactions que aponta para este tipo de título. */
    abstract public function transactionColumn(): string;

    /** Quanto falta: valor + juros + multa − desconto − impostos retidos − pago. Cancelado não deve nada. */
    public function balance(): string
    {
        if ($this->status === 'canceled') {
            return '0.00';
        }

        return Dec::round(Dec::sub(Dec::add((string) $this->amount, (string) $this->interest, (string) $this->penalty),
            Dec::add((string) $this->discount, (string) $this->retention_total, (string) $this->amount_paid)));
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true) && $this->due_date->toDateString() < LocalDay::today();
    }

    #[Scope]
    protected function unsettled(Builder $query): void
    {
        $query->whereIn('status', self::OPEN_STATUSES);
    }

    #[Scope]
    protected function overdue(Builder $query): void
    {
        $query->whereIn('status', self::OPEN_STATUSES)->whereDate('due_date', '<', LocalDay::today());
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class, $this->transactionColumn())->orderBy('created_at')->orderBy('id');
    }

    /** Rateio entre centros de custo (vazio = sem centro de custo). */
    public function allocations(): HasMany
    {
        return $this->hasMany(TitleAllocation::class, $this->transactionColumn())->orderBy('position')->orderBy('id');
    }

    /** "base:{id}" ou "plan:{id}", como o formulário envia. */
    public function stage(): ?string
    {
        return match (true) {
            $this->budget_group_id !== null => "base:{$this->budget_group_id}",
            $this->schedule_task_id !== null => "plan:{$this->schedule_task_id}",
            default => null,
        };
    }
}
