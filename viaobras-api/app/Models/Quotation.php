<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cotação de uma solicitação aprovada (Fase 7B). Situação, fechamento e cancelamento são gravados pelo
 * QuotationService (não preenchíveis). Não é excluída: é cancelada, com motivo.
 */
class Quotation extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['code', 'notes'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'request_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(QuotationSupplier::class)->orderBy('id');
    }
}
