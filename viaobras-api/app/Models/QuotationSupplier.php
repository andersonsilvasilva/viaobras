<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fornecedor convidado a cotar, com o prazo e as condições da proposta dele (7B). */
class QuotationSupplier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['quotation_id', 'supplier_id', 'delivery_days', 'payment_terms', 'notes'];

    protected function casts(): array
    {
        return ['delivery_days' => 'integer'];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(QuotationPrice::class);
    }
}
