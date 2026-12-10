<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Folha de ponto: um dia de um funcionário. */
class EmployeePunch extends Model
{
    use BelongsToTenant;

    protected $fillable = ['employee_id', 'date', 'start_1', 'end_1', 'start_2', 'end_2', 'note'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
