<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Credencial da IA da plataforma: chave cifrada, escondida da serialização e jamais enviada à API ou à auditoria. */
class PlatformAiSetting extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return ['api_key' => 'encrypted', 'active' => 'boolean', 'last_checked_at' => 'datetime'];
    }
}
