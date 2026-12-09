<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item do pedido (7B): descrição, unidade, quantidade e preço COPIADOS no momento do pedido. */
class PurchaseOrderItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['order_id', 'request_item_id', 'description', 'unit_code', 'quantity', 'unit_price', 'total_value', 'sort_order'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'quantity_received' => 'decimal:4', 'unit_price' => 'decimal:4', 'total_value' => 'decimal:2', 'sort_order' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function requestItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestItem::class, 'request_item_id');
    }
}
