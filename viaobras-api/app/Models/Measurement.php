<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Medição do contrato (Fase 5B). Número, status, valores e título são gravados pelos serviços (não preenchíveis). */
class Measurement extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'canceled'];

    /** Estados que impedem abrir outra medição no contrato (D-P52). */
    public const OPEN = ['draft', 'submitted', 'rejected'];

    protected $fillable = ['period_start', 'period_end', 'notes'];

    protected $attributes = ['status' => 'draft', 'gross_value' => '0.00', 'retention_value' => '0.00', 'net_value' => '0.00'];

    protected function casts(): array
    {
        return [
            'number' => 'integer', 'period_start' => 'date', 'period_end' => 'date', 'submitted_at' => 'immutable_datetime',
            'gross_value' => 'decimal:2', 'retention_percent' => 'decimal:4', 'retention_value' => 'decimal:2', 'net_value' => 'decimal:2',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MeasurementItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(AccountPayable::class, 'payable_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(AccountReceivable::class, 'receivable_id');
    }
}
