<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

/**
 * Writes statistics rows as CSV, a row at a time, with every text cell made safe for a spreadsheet.
 */
final class PerformanceExport
{
    /** The columns of an export of every day of every listing. */
    public const array DAILY_HEADER = ['Date', 'Clinic', 'Provider', 'Listing type', 'Service lines', 'Measure', 'Value'];

    /** The columns of an export of each day's total over the listings chosen. */
    public const array ROLLUP_HEADER = ['Date', 'Measure', 'Value'];

    /**
     * A cell a spreadsheet would read as text however it begins.
     *
     * A cell starting with `=`, `+`, `-` or `@`, or a tab or a carriage return a spreadsheet skips over before it
     * reads one of those, would run as a formula, so it is written with a quote in front of it.
     */
    public static function safe(string $cell): string
    {
        return $cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false ? "'".$cell : $cell;
    }

    /**
     * Write a header and then each row to an open stream.
     *
     * @param  resource  $stream  The open stream.
     * @param  list<string>  $header  The column names.
     * @param  iterable<int, array<int, string|int>>  $rows  The rows, which are read one at a time.
     */
    public static function write($stream, array $header, iterable $rows): void
    {
        self::line($stream, $header);

        foreach ($rows as $row) {
            self::line($stream, $row);
        }
    }

    /**
     * Write what the rows cover, below them, one sentence to a line after a blank line.
     *
     * A file opened later still tells a missing figure from a zero, and it does so when it has no rows at all.
     *
     * @param  resource  $stream  The open stream.
     * @param  list<string>  $notes  The sentences.
     */
    public static function notes($stream, array $notes): void
    {
        self::line($stream, []);
        self::line($stream, ['Coverage']);

        foreach ($notes as $note) {
            self::line($stream, [$note]);
        }
    }

    /**
     * The total of every day and measure over the listings the rows are of, oldest day first and each day's measures by name.
     *
     * @param  iterable<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int}>  $rows  Rows of day, clinic, provider, listing type, service lines, measure and value.
     * @return list<array{0: string, 1: string, 2: int}> Rows of day, measure and total.
     */
    public static function rollup(iterable $rows): array
    {
        /** @var array<string, array<string, int>> $totals */
        $totals = [];

        foreach ($rows as $row) {
            $totals[$row[0]][$row[5]] = ($totals[$row[0]][$row[5]] ?? 0) + $row[6];
        }

        ksort($totals);
        $rolled = [];

        foreach ($totals as $day => $measures) {
            ksort($measures);

            foreach ($measures as $measure => $total) {
                $rolled[] = [$day, $measure, $total];
            }
        }

        return $rolled;
    }

    /**
     * @param  resource  $stream
     * @param  array<int, string|int>  $row
     */
    private static function line($stream, array $row): void
    {
        fputcsv($stream, array_map(static fn (string|int $cell): string|int => is_string($cell) ? self::safe($cell) : $cell, $row), ',', '"', '');
    }
}
