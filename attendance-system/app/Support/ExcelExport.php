<?php

namespace App\Support;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Writes a readable Arabic XLSX sheet: RTL, styled header, frozen header row,
 * and every column sized to its longest value so nothing is hidden.
 */
class ExcelExport
{
    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    public static function write(string $path, array $headers, array $rows): void
    {
        $options = new Options();
        foreach (self::columnWidths($headers, $rows) as $index => $width) {
            $options->setColumnWidth($width, $index + 1);
        }

        $writer = new XlsxWriter($options);
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setSheetView(new SheetView(
            rightToLeft: true,
            // OpenSpout: freezeRow is the first unfrozen row, so 2 freezes the header.
            freezeRow: 2,
        ));

        $headerStyle = new Style(
            fontBold: true,
            fontSize: 12,
            fontColor: 'FFFFFF',
            cellAlignment: CellAlignment::CENTER,
            cellVerticalAlignment: CellVerticalAlignment::CENTER,
            backgroundColor: '1F4E79',
        );
        $writer->addRow(Row::fromValuesWithStyle($headers, $headerStyle));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }

        $writer->close();
    }

    /**
     * Width per column in Excel units, fitted to the longest value.
     * Arabic glyphs render wider than the default font's digits, so they
     * get extra room; the result is clamped to sane bounds.
     *
     * @return array<int, float>
     */
    public static function columnWidths(array $headers, array $rows): array
    {
        $widths = [];
        foreach ($headers as $index => $header) {
            $longest = self::displayLength((string) $header);
            foreach ($rows as $row) {
                $longest = max($longest, self::displayLength((string) ($row[$index] ?? '')));
            }
            $widths[$index] = max(12.0, min(55.0, $longest + 3));
        }

        return $widths;
    }

    private static function displayLength(string $value): float
    {
        $length = 0.0;
        foreach (mb_str_split($value) as $char) {
            // Arabic block characters are wider than Latin/digits.
            $length += preg_match('/\p{Arabic}/u', $char) ? 1.25 : 1.0;
        }

        return $length;
    }
}
