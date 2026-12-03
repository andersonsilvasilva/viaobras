<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Linha do boletim. Gravada só pelo MeasurementService, com a medição em rascunho. */
class MeasurementItem extends Model
{
    use BelongsToTenant;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity_previous' => 'decimal:4', 'quantity_period' => 'decimal:4', 'unit_price' => 'decimal:2', 'value' => 'decimal:2'];
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }
}
