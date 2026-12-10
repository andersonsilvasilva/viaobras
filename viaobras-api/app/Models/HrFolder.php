<?php

namespace App\Models;

use App\Modules\Registry\Concerns\HasPublicUuid;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pasta de documentos do RH. */
class HrFolder extends Model
{
    use BelongsToTenant, HasPublicUuid;

    protected $fillable = ['name'];

    public function files(): HasMany
    {
        return $this->hasMany(HrFolderFile::class, 'folder_id');
    }
}
