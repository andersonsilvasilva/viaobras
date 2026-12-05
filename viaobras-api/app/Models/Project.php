<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Shared\Exceptions\DomainRuleException;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Obra. Responsável técnico = funcionário da mesma empresa (FK no banco); cliente da mesma empresa (regra aqui).
 * O status só muda pelo ProjectStatusService (transição permitida + histórico + auditoria, D-P27).
 */
class Project extends Model
{
    use BelongsToTenant, HasPublicUuid, SoftDeletes;

    public const STATUSES = ['planning', 'in_progress', 'paused', 'delayed', 'completed', 'canceled'];

    /** Ativas = em andamento ou a iniciar (aba do painel, A-46; limite do plano). */
    public const ACTIVE = ['planning', 'in_progress', 'paused', 'delayed'];

    /** Transições permitidas (D-P27). Estados finais não saem. */
    public const TRANSITIONS = [
        'planning' => ['in_progress', 'canceled'],
        'in_progress' => ['paused', 'delayed', 'completed', 'canceled'],
        'paused' => ['in_progress', 'canceled'],
        'delayed' => ['in_progress', 'paused', 'completed', 'canceled'],
        'completed' => ['in_progress'], // reabertura: só administrador, com motivo (ProjectController::changeStatus)
        'canceled' => [],
    ];

    protected $fillable = [
        'company_id', 'customer_id', 'code', 'name', 'description', 'technical_manager_id', 'foreman_id', 'contract_value', 'built_area', 'duration_months', 'cno', 'social_charges_regime',
        'progress', 'start_date', 'expected_end_date', 'actual_end_date',
    ];

    protected $attributes = ['status' => 'planning', 'progress' => 0];

    protected function casts(): array
    {
        return [
            'contract_value' => 'decimal:2', 'progress' => 'integer', 'built_area' => 'decimal:2', 'duration_months' => 'integer',
            'start_date' => 'date', 'expected_end_date' => 'date', 'actual_end_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $project): void {
            if ($project->customer_id !== null && $project->isDirty(['customer_id', 'company_id'])) {
                $customer = Customer::query()->find($project->customer_id);
                if ($customer !== null && (int) $customer->company_id !== (int) $project->company_id) {
                    throw new DomainRuleException('O cliente da obra deve ser da mesma empresa.');
                }
            }
        });
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function technicalManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'technical_manager_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(ProjectAddress::class);
    }

    /** Endereço do canteiro (o primeiro de tipo `site`): editado no próprio formulário da obra e usado no mapa (A-47). */
    public function siteAddress(): HasOne
    {
        return $this->hasOne(ProjectAddress::class)->where('kind', 'site')->oldest('id');
    }

    public function phases(): HasMany
    {
        return $this->hasMany(ProjectPhase::class);
    }

    /** Encarregado (A-46): funcionário da mesma empresa (FK composta). */
    public function foreman(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'foreman_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(ProjectStatusHistory::class);
    }
}
