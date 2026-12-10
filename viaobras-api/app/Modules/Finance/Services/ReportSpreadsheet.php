<?php

namespace App\Modules\Finance\Services;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Planilha .xlsx dos relatórios do Financeiro, com os mesmos quadros da tela. Texto entra sempre como texto (nunca como
 * fórmula) e os valores como número, para somar no Excel.
 */
final class ReportSpreadsheet
{
    private const MONEY = '#,##0.00;[Red]-#,##0.00';

    /** @param array{title: string, details?: list<string>, header: array{name: string, lines: list<string>, issued: string}, tables: list<array{title: string, columns: list<string>, rows: list<array{label: string, cells: list<?string>, strong?: bool, indent?: ?int}>}>} $report */
    public function render(array $report, string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('Relatório');
        $sheet->setColumnWidth(55, 1);
        $widest = max(array_map(fn (array $t) => count($t['columns']), $report['tables']));
        $widest > 0 && $sheet->setColumnWidthForRange(18, 2, $widest + 1);

        $line = fn (string $text, Style $style = new Style) => $writer->addRow(new Row([new StringCell($text, $style)]));
        $muted = new Style(fontColor: '6B7280');

        $line($report['header']['name'], new Style(fontBold: true, fontSize: 14, fontColor: '0A2E66'));
        array_map(fn (string $text) => $line($text, $muted), $report['header']['lines']);
        $writer->addRow(new Row([]));
        $line($report['title'], new Style(fontBold: true, fontSize: 12));
        array_map(fn (string $text) => $line($text), $report['details'] ?? []);
        $line($report['header']['issued'], $muted);

        foreach ($report['tables'] as $table) {
            $head = new Style(fontBold: true, fontColor: Color::WHITE, backgroundColor: '0052D4');
            $writer->addRow(new Row([]));
            $writer->addRow(new Row(array_map(fn (string $v) => new StringCell($v, $head), [$table['title'], ...$table['columns']])));
            foreach ($table['rows'] as $row) {
                $strong = (bool) ($row['strong'] ?? false);
                $label = str_repeat('    ', (int) ($row['indent'] ?? 0)).$row['label'];
                $writer->addRow(new Row([
                    new StringCell($label, $this->style($strong)),
                    ...array_map(fn (?string $v) => $this->value((string) $v, $strong), $row['cells']),
                ]));
            }
        }

        $writer->close();
    }

    private function value(string $value, bool $strong): Cell
    {
        return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1
            ? new NumericCell((float) $value, $this->style($strong, self::MONEY))
            : new StringCell($value, $this->style($strong));
    }

    private function style(bool $strong, ?string $format = null): Style
    {
        return new Style(fontBold: $strong, backgroundColor: $strong ? 'EAF1FF' : null, format: $format);
    }
}
