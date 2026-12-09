<?php

namespace App\Models;

use App\Modules\Finance\Models\AccountTitle;
use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Pedido de compra (Fase 7B, FASE7B_MODELO.md): um fornecedor, uma solicitação, com ou sem cotação (D-P158). Situação,
 * total, níveis e título do Financeiro são gravados pelos serviços (não preenchíveis). Exclusão (lógica) só do rascunho
 * nunca enviado.
 */
class PurchaseOrder extends Model
{
    use BelongsToTenant, HasPublicUuid, SoftDeletes;

    public const STATUSES = ['draft', 'pending', 'approved', 'issued', 'partially_received', 'received', 'rejected', 'canceled'];

    /** Situações que ainda contam como pedido da solicitação (o resto não segura a solicitação em "com pedido"). */
    public const LIVE = ['draft', 'pending', 'approved', 'issued', 'partially_received', 'received'];

    /** Pedidos em que o material pode chegar (Fase 7C). */
    public const RECEIVABLE = ['issued', 'partially_received'];

    protected $fillable = ['code', 'delivery_days', 'payment_terms', 'notes', 'total_value'];

    protected $attributes = ['status' => 'draft', 'total_value' => '0.00', 'two_levels' => false];

    protected function casts(): array
    {
        return [
            'total_value' => 'decimal:2', 'two_levels_limit' => 'decimal:2', 'two_levels' => 'boolean', 'delivery_days' => 'integer',
            'submitted_at' => 'datetime', 'issued_on' => 'date',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'request_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(AccountPayable::class, 'payable_id');
    }

    public function title(): ?AccountTitle
    {
        return $this->payable;
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'order_id')->orderBy('sort_order')->orderBy('id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(PurchaseApproval::class, 'order_id')->orderBy('cycle')->orderBy('level');
    }

    public function history(): HasMany
    {
        return $this->hasMany(PurchaseOrderHistory::class, 'order_id')->orderBy('changed_at')->orderBy('id');
    }
}
