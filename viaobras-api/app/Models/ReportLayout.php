<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Relatório gerencial montado pela organização. */
class ReportLayout extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['name', 'structure', 'income_tax', 'expense_tax'];

    protected $attributes = ['income_tax' => 'detail', 'expense_tax' => 'gross'];

    protected function casts(): array
    {
        return ['structure' => 'array'];
    }
}
