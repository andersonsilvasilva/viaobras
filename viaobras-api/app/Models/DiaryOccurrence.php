<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Ocorrência ou comentário do RDO (6C). */
class DiaryOccurrence extends Model
{
    use BelongsToTenant;

    protected $table = 'diary_occurrences';

    protected $fillable = ['diary_id', 'kind', 'description', 'impact'];
}
