<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conta financeira (banco, caixa, cartão). O saldo não é guardado: é calculado das movimentações (D-09). */
class FinancialAccount extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const KINDS = ['bank', 'cash', 'card'];

    protected $fillable = ['company_id', 'name', 'kind', 'bank_branch_id', 'account_number', 'opening_balance', 'opening_date', 'status'];

    protected $attributes = ['status' => 'active', 'opening_balance' => '0.00'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'opening_date' => 'date'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankBranch(): BelongsTo
    {
        return $this->belongsTo(BankBranch::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class, 'account_id');
    }
}
