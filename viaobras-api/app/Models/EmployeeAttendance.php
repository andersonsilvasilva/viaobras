<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Anotação do dia no controle diário do RH (justificativa, observação e anexos). */
class EmployeeAttendance extends Model
{
    use BelongsToTenant;

    protected $fillable = ['employee_id', 'date', 'absence_reason_id', 'note'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
