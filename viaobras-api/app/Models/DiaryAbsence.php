<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ausência lançada no RDO. */
class DiaryAbsence extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_absences';

    protected $fillable = ['diary_id', 'employee_id', 'description', 'reason_name', 'note'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }
}
