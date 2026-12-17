<?php

namespace App\Modules\Notifications\Support;

/** Celular do WhatsApp: só dígitos; com DDD (10 ou 11 dígitos) ganha o 55. Exterior: 12 a 15 dígitos. */
final class PhoneNumber
{
    public static function normalize(?string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $input) ?? '';
        $full = in_array(strlen($digits), [10, 11], true) ? '55'.$digits : $digits;

        return preg_match('/^\d{12,15}$/', $full) === 1 ? $full : null;
    }

    /** "5547999998888" → "+55 (47) 99999-8888" (só para o Brasil; outros voltam com +). */
    public static function pretty(?string $digits): string
    {
        if ($digits === null || $digits === '') {
            return '';
        }
        if (preg_match('/^55(\d{2})(\d{4,5})(\d{4})$/', $digits, $m) === 1) {
            return "+55 ({$m[1]}) {$m[2]}-{$m[3]}";
        }

        return '+'.$digits;
    }
}
