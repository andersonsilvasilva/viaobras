<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Justificativa de ausência. */
class AbsenceReason extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'requires_document', 'excuses_absence', 'notes', 'status'];

    protected $attributes = ['status' => 'active', 'requires_document' => 'review', 'excuses_absence' => 'review'];
}
