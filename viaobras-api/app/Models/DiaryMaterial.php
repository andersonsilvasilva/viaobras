<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Material recebido ou utilizado, lançado no RDO (6C). */
class DiaryMaterial extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_materials';

    protected $fillable = ['diary_id', 'movement', 'resource_id', 'description', 'unit_code', 'quantity', 'supplier_id', 'purchase_request_item_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4'];
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class, 'resource_id')->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id')->withTrashed();
    }

    public function requestItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestItem::class, 'purchase_request_item_id');
    }
}
