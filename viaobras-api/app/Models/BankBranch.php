<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Agência bancária (global, dado público). */
class BankBranch extends Model
{
    public $timestamps = false;

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    /** @return array<string, ?string> */
    public function summary(): array
    {
        $this->loadMissing('bank');

        return [
            'cnpj' => $this->cnpj,
            'code' => $this->code,
            'name' => $this->name,
            'bank_code' => $this->bank->code,
            'bank' => $this->bank->name,
            'state' => $this->state,
            'city' => $this->city,
            'address' => implode(', ', array_filter([$this->street, $this->number, $this->district])),
        ];
    }
}
