<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Credenciais do provedor de pagamento da plataforma (uma linha por provedor). Token e segredo ficam cifrados no banco,
 * escondidos da serialização e nunca vão para a API nem para a auditoria. Gravada só pelo PaymentProviderSettings.
 */
class PlatformPaymentSetting extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['access_token', 'webhook_secret'];

    protected function casts(): array
    {
        return ['access_token' => 'encrypted', 'webhook_secret' => 'encrypted', 'active' => 'boolean', 'last_checked_at' => 'datetime'];
    }
}
