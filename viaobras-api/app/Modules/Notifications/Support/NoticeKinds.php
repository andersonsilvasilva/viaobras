<?php

namespace App\Modules\Notifications\Support;

/**
 * As situações de aviso que a pessoa pode escolher receber por WhatsApp. Cada tipo de aviso (`measurement.submitted`…)
 * pertence a uma situação; a escolha é por situação.
 */
final class NoticeKinds
{
    /** situação => [rótulo, tipos de aviso] */
    public const KINDS = [
        'measurements' => ['Medições: aguardando aprovação, aprovadas e reprovadas', ['measurement.submitted', 'measurement.approved', 'measurement.rejected']],
        'finance' => ['Resumo diário do Financeiro (contas vencidas e a vencer)', ['finance.due']],
        'invitations' => ['Convite aceito', ['invitation.accepted']],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::KINDS);
    }

    /** A situação a que o tipo de aviso pertence (ou null). */
    public static function kindOf(string $type): ?string
    {
        foreach (self::KINDS as $key => [, $types]) {
            if (in_array($type, $types, true)) {
                return $key;
            }
        }

        return null;
    }

    /** @return list<array{key: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'label' => self::KINDS[$key][0]], self::keys());
    }
}
