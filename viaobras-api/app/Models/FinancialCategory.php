<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Categoria de receita ou despesa (Fase 8A). Sem exclusão: fica inativa. */
class FinancialCategory extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const KINDS = ['income', 'expense'];

    protected $fillable = ['name', 'kind', 'status'];

    protected $attributes = ['status' => 'active'];
}
