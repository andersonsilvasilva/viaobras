<?php

namespace App\Models;

use App\Modules\Finance\Models\AccountTitle;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Conta a receber (Fase 8A). */
class AccountReceivable extends AccountTitle
{
    protected $table = 'accounts_receivable';

    public function transactionColumn(): string
    {
        return 'receivable_id';
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }
}
