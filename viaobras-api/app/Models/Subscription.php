<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Assinatura de uma organização (tabela da PLATAFORMA, sem escopo de tenant). Valores congelados na contratação.
 * Só a cancelada pode ser "excluída" (exclusão lógica): cobranças e baixas continuam no banco.
 */
class Subscription extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = [];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return ['first_due_on' => 'date', 'cancelled_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'organization_id')->withTrashed();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class)->orderBy('sequence');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
