<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ajuste de estoque (Fase 7C, D-P169): contagem, perda, avaria ou correção; perda e diferença para menos esperam aprovação. */
class StockAdjustment extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const REASONS = ['count', 'loss', 'damage', 'correction'];

    protected $fillable = ['code', 'reason', 'delta', 'counted_quantity', 'notes'];

    protected $attributes = ['status' => 'pending', 'approved_by_creator' => false];

    protected function casts(): array
    {
        return ['delta' => 'decimal:4', 'counted_quantity' => 'decimal:4', 'decided_at' => 'datetime', 'approved_by_creator' => 'boolean'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
