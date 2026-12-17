<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Forma de pagamento da organização (8D), sempre de um dos tipos fixos. Sem exclusão: fica inativa. */
class PaymentMethod extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['name', 'kind', 'status'];

    protected $attributes = ['status' => 'active'];

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return $this->only(['uuid', 'name', 'kind', 'status']);
    }
}
