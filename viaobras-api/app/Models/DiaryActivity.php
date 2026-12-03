<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Atividade executada ou paralisada no RDO (6C). `applied_percent` é gravado só pela aprovação. */
class DiaryActivity extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_activities';

    protected $fillable = ['diary_id', 'task_id', 'description', 'status', 'mode', 'quantity', 'percent', 'reason'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'percent' => 'decimal:2', 'applied_percent' => 'decimal:2'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class, 'task_id');
    }
}
