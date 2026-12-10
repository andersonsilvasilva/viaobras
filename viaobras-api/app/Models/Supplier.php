<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Registry\Concerns\IsRegistryParty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pertence a uma empresa do tenant (D-P17); `type` person exige CPF, company exige CNPJ. */
class Supplier extends Model
{
    use HasPublicUuid, IsRegistryParty;

    public const TYPES = ['person', 'company'];

    protected $fillable = ['company_id', 'type', 'document_number', 'legal_name', 'trade_name', 'email', 'phone', 'status', 'bank_accounts'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['bank_accounts' => 'array'];
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(SupplierAddress::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(SupplierContact::class);
    }
}
