<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Vínculo polimórfico documento ↔ cadastro (única tabela polimórfica; donos da Fase 3 incluídos por D-P19).
 * Crie SEMPRE pelo DocumentStorage::link(), que confere o dono no tenant ativo.
 */
class DocumentLink extends Model
{
    use BelongsToTenant;

    public const LINKABLE_TYPES = ['company', 'company_branch', 'customer', 'supplier', 'employee', 'equipment', 'project', 'contract', 'contract_addendum', 'purchase_request', 'construction_diary', 'measurement', 'purchase_order', 'goods_receipt', 'employee_document', 'employee_attendance', 'hr_folder_file', 'account_payable', 'account_receivable'];

    protected $guarded = ['*'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }
}
