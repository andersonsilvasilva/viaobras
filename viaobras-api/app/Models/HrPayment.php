<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Pagamento de pessoal (folha, vales, adiantamento...) de uma competência. */
class HrPayment extends Model
{
    use BelongsToTenant, HasPublicUuid, SoftDeletes;

    public const TYPES = ['payroll', 'food_voucher', 'meal_voucher', 'health_plan', 'life_insurance', 'transport', 'cost_aid', 'lodging', 'advance',
        'day_laborer', 'weekly', 'biweekly', 'thirteenth_salary', 'fgts', 'inss', 'vacation', 'productivity_bonus', 'family_allowance', 'overtime'];

    protected $fillable = ['paid_on', 'competence', 'type', 'status', 'created_by', 'approved_by', 'approved_at'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['paid_on' => 'date', 'competence' => 'date', 'approved_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(HrPaymentItem::class, 'payment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
