<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ficha de estoque de um material do catálogo (Fase 7C): descrição e unidade copiadas; estoque mínimo opcional. */
class InventoryItem extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['resource_id', 'description', 'unit_code', 'min_stock'];

    protected function casts(): array
    {
        return ['min_stock' => 'decimal:4'];
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }
}
