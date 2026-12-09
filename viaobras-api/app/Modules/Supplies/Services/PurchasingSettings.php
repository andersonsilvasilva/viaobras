<?php

namespace App\Modules\Supplies\Services;

use App\Models\TenantSetting;

/**
 * Configurações de compras da organização (D-P153). Fica em `tenant_settings` (chave `purchasing.two_level_limit`),
 * que o administrador já edita; valor ausente = padrão; valor vazio = nunca exige dois níveis.
 */
final class PurchasingSettings
{
    public const KEY = 'purchasing.two_level_limit';

    public const DEFAULT_LIMIT = '10000.00';

    /** Valor do pedido acima do qual são necessários dois aprovadores; null = sempre um nível. */
    public function twoLevelLimit(): ?string
    {
        $setting = TenantSetting::query()->where('setting_key', self::KEY)->first();
        if ($setting === null) {
            return self::DEFAULT_LIMIT;
        }

        $value = $setting->setting_value['value'] ?? null;
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $value = str_replace(',', '.', trim((string) $value));

        return preg_match('/^\d{1,11}(\.\d{1,2})?$/', $value) === 1 ? bcadd($value, '0', 2) : self::DEFAULT_LIMIT;
    }
}
