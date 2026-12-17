<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Aviso de uma pessoa na organização ativa. Só `read_at` muda depois de criado. */
class Notification extends Model
{
    use BelongsToTenant, HasPublicUuid;

    public const UPDATED_AT = null;

    protected $table = 'notifications';

    protected $fillable = ['type', 'title', 'body', 'link', 'dedupe_key'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
