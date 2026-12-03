<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Visita registrada no RDO (6C). */
class DiaryVisit extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_visits';

    protected $fillable = ['diary_id', 'visitor_name', 'organization', 'purpose', 'arrived_at', 'left_at'];
}
