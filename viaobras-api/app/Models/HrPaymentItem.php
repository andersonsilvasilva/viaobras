<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Quanto cada funcionário recebe num pagamento. */
class HrPaymentItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['payment_id', 'employee_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(HrPaymentAllocation::class, 'item_id');
    }
}
