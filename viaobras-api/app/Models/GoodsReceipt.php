<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Recebimento de material de um pedido (Fase 7C): em partes ou de uma vez, com nota fiscal; estorno com motivo. */
class GoodsReceipt extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['code', 'received_on', 'invoice_number', 'notes'];

    protected $attributes = ['status' => 'posted'];

    protected function casts(): array
    {
        return ['received_on' => 'date', 'canceled_at' => 'datetime'];
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'canceled_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class, 'receipt_id')->orderBy('id');
    }
}
