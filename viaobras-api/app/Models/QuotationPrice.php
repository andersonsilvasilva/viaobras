<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Preço unitário de um fornecedor para um item da solicitação (7B). Sem linha = não cotou. */
class QuotationPrice extends Model
{
    use BelongsToTenant;

    protected $fillable = ['quotation_supplier_id', 'request_item_id', 'unit_price'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:4'];
    }

    public function quotationSupplier(): BelongsTo
    {
        return $this->belongsTo(QuotationSupplier::class);
    }

    public function requestItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestItem::class, 'request_item_id');
    }
}
