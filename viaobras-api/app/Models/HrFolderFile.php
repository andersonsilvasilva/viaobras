<?php

namespace App\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Item de uma pasta do RH. Os arquivos são Documentos ligados a este item. */
class HrFolderFile extends Model
{
    use BelongsToTenant;

    protected $fillable = ['folder_id', 'name', 'description', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'date'];
    }
}
