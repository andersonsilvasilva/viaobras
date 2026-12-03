<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Equipamento lançado no RDO (6C). */
class DiaryEquipment extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_equipment';

    protected $fillable = ['diary_id', 'equipment_id', 'description', 'hours_used'];

    protected function casts(): array
    {
        return ['hours_used' => 'decimal:2'];
    }

    public function equipmentRecord(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'equipment_id')->withTrashed();
    }
}
