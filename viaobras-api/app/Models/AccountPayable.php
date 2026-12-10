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

    /** Favorecido quando a conta vem do RH (no lugar do fornecedor). */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function hrPayment(): BelongsTo
    {
        return $this->belongsTo(HrPayment::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id')->withTrashed();
    }
}
