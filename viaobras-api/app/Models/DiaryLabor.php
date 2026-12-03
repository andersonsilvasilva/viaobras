<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mão de obra lançada no RDO (6C). */
class DiaryLabor extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_labor';

    protected $fillable = ['diary_id', 'employee_id', 'job_title_id', 'description', 'headcount', 'hours'];

    protected function casts(): array
    {
        return ['headcount' => 'integer', 'hours' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }
}
