<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Centro de custo (8C): onde o custo ou a receita se classifica, além da obra. Sem exclusão: fica inativo. */
class CostCenter extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['code', 'name', 'status'];

    protected $attributes = ['status' => 'active'];

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return $this->only(['uuid', 'code', 'name', 'status']);
    }
}
