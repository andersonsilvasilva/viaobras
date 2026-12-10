<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementLine extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['statement_id', 'account_id', 'fitid', 'posted_on', 'amount', 'description', 'transaction_id'];

    protected function casts(): array
    {
        return ['posted_on' => 'date', 'amount' => 'decimal:2'];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'transaction_id');
    }
}
