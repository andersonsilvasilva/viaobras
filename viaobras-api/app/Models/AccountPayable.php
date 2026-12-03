<?php

namespace App\Models;

use App\Modules\Finance\Models\AccountTitle;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Conta a pagar (Fase 8A). */
class AccountPayable extends AccountTitle
{
    protected $table = 'accounts_payable';

    public function transactionColumn(): string
    {
        return 'payable_id';
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id')->withTrashed();
    }
}
