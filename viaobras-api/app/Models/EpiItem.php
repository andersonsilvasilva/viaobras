<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** EPI ou uniforme cadastrado pela organização. */
class EpiItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'unit', 'status'];

    protected $attributes = ['status' => 'active', 'unit' => 'und'];
}
