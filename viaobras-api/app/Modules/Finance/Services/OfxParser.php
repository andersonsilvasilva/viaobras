<?php

namespace App\Modules\Finance\Services;

use App\Modules\Shared\Exceptions\DomainRuleException;
use Carbon\CarbonImmutable;

/** Lê o extrato OFX dos bancos, tanto no formato antigo (SGML, sem fechar as marcas) quanto em XML. */
final class OfxParser
{
    /** @return array{account: string, start: string, end: string, lines: list<array{fitid: string, posted_on: string, amount: string, description: string}>} */
    public function parse(string $content): array
    {
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        preg_match_all('~<STMTTRN>(.*?)(?=</STMTTRN>|<STMTTRN>|</BANKTRANLIST>|$)~is', $content, $blocks);

        $lines = [];
        $seen = [];
        foreach ($blocks[1] as $block) {
            $date = $this->date($this->tag($block, 'DTPOSTED'));
            $amount = str_replace(',', '.', $this->tag($block, 'TRNAMT'));
            if ($date === null || ! is_numeric($amount) || (float) $amount === 0.0) {
                continue;
            }
            $description = trim(implode(' - ', array_unique(array_filter([$this->tag($block, 'NAME'), $this->tag($block, 'MEMO')]))));
            $fitid = $this->tag($block, 'FITID') ?: sha1($date.$amount.$description);
            // há banco que repete o identificador no mesmo arquivo
            $seen[$fitid] = ($seen[$fitid] ?? 0) + 1;

            $lines[] = [
                'fitid' => mb_substr($fitid, 0, 110).($seen[$fitid] > 1 ? "#{$seen[$fitid]}" : ''),
                'posted_on' => $date,
                'amount' => number_format((float) $amount, 2, '.', ''),
                'description' => mb_substr($description ?: 'Sem descrição', 0, 200),
            ];
        }
        if ($lines === []) {
            throw new DomainRuleException('Não encontrei lançamentos neste arquivo. Envie o extrato no formato OFX, gerado pelo banco.');
        }
        $dates = array_column($lines, 'posted_on');

        return [
            'account' => $this->tag($content, 'ACCTID'),
            'start' => min($this->date($this->tag($content, 'DTSTART')) ?? min($dates), min($dates)),
            'end' => max($this->date($this->tag($content, 'DTEND')) ?? max($dates), max($dates)),
            'lines' => $lines,
        ];
    }

    /**
     * O número informado na conta é o mesmo do extrato? Cada banco escreve de um jeito: com ou sem a agência na frente,
     * com ou sem o dígito. Sem número de um dos lados não há o que comparar.
     */
    public function sameAccount(?string $registered, string $inFile): bool
    {
        $digits = fn (?string $v) => ltrim((string) preg_replace('/\D/', '', (string) $v), '0');
        [$mine, $theirs] = [$digits($registered), $digits($inFile)];
        if ($mine === '' || $theirs === '') {
            return true;
        }

        return str_ends_with($theirs, $mine) || str_ends_with($mine, $theirs)
            // extrato sem o dígito verificador
            || (strlen($mine) > 4 && str_ends_with($theirs, substr($mine, 0, -1)));
    }

    private function tag(string $block, string $tag): string
    {
        return preg_match("~<{$tag}>([^<\r\n]*)~i", $block, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8')) : '';
    }

    private function date(string $value): ?string
    {
        if (! preg_match('~^(\d{4})(\d{2})(\d{2})~', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::createFromDate((int) $m[1], (int) $m[2], (int) $m[3])->toDateString();
    }
}
