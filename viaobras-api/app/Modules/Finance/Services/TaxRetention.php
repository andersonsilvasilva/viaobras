<?php

namespace App\Modules\Finance\Services;

use App\Modules\Budgets\Support\Dec;
use App\Modules\Shared\Exceptions\DomainRuleException;

/**
 * Impostos do lançamento (a pagar ou a receber): cada um tem % sobre o valor bruto e a marca "reter". Só os retidos
 * entram no total retido, que reduz o que realmente se paga ou recebe. Os não retidos ficam como informação.
 */
final class TaxRetention
{
    /** @var array<string, string> */
    public const LABELS = [
        'inss' => 'INSS', 'iss' => 'ISS', 'irrf' => 'IRRF', 'retencao_tecnica' => 'Retenção técnica',
        'pis' => 'PIS', 'cofins' => 'COFINS', 'csll' => 'CSLL',
    ];

    /**
     * @param  list<array{key: string, percent: numeric-string|float|int, retain?: bool}>|null  $taxes
     * @return array{taxes: list<array{key: string, percent: string, retain: bool, value: string}>|null, retention_total: string}
     */
    public function calculate(?array $taxes, string $amount): array
    {
        $rows = [];
        $total = '0.00';
        foreach ($taxes ?? [] as $tax) {
            $percent = Dec::round((string) $tax['percent']);
            if (Dec::cmp($percent, '0') !== 1) {
                continue; // imposto sem percentual não é guardado
            }
            $value = Dec::round(bcdiv(bcmul($amount, $percent, 6), '100', 6));
            $retain = (bool) ($tax['retain'] ?? false);
            $rows[] = ['key' => $tax['key'], 'percent' => $percent, 'retain' => $retain, 'value' => $value];
            if ($retain) {
                $total = Dec::add($total, $value);
            }
        }
        if (Dec::cmp($total, $amount) === 1) {
            throw new DomainRuleException('Os impostos retidos passam do valor do lançamento.');
        }

        return ['taxes' => $rows === [] ? null : $rows, 'retention_total' => Dec::round($total)];
    }
}
