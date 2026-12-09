<?php

namespace App\Models;

use App\Modules\Audit\ImmutableBuilder;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Aprovação de um nível do pedido (7B) — append-only. Só o PurchaseOrderWorkflow cria. */
class PurchaseApproval extends Model
{
    use BelongsToTenant;

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime', 'level' => 'integer', 'cycle' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('purchase_approvals é append-only: atualização proibida.'));
        static::deleting(fn () => throw new LogicException('purchase_approvals é append-only: exclusão proibida.'));
    }

    public function newEloquentBuilder($query): ImmutableBuilder
    {
        return new ImmutableBuilder($query);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
