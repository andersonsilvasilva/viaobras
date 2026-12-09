<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Depósito (Fase 7C, D-P162): da empresa, e opcionalmente de uma obra. Um por obra nasce sozinho no primeiro
 * recebimento (`default_for_project_id`). Não se exclui: inativa.
 */
class Warehouse extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['code', 'name', 'status'];

    protected $attributes = ['status' => 'active'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
