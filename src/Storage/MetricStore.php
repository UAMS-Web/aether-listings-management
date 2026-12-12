<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * Where daily performance metrics are kept.
 */
interface MetricStore
{
    /**
     * Store a metric, or replace the value already stored for its location, metric and day.
     *
     * A replaced value keeps the date the row was first stored.
     *
     * @param  DailyMetric  $metric  The figure Google returned.
     * @param  DateTimeImmutable  $now  When it was fetched.
     * @return bool False when this row was purged and may not be stored again.
     */
    public function save(DailyMetric $metric, DateTimeImmutable $now): bool;

    /**
     * Drop the figure stored for a location, metric and day, which Google now
     * reports as zero. Does nothing where none is stored. A figure saved again
     * for that day keeps the date the first one was stored.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $metric  Google's metric name.
     * @param  string  $date  The day measured, `YYYY-MM-DD`.
     */
    public function zero(string $location, string $metric, string $date): void;

    /**
     * One location's figures for one metric over a range of days, oldest first.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $metric  Google's metric name.
     * @param  string  $from  The first day, `YYYY-MM-DD`.
     * @param  string  $to  The last day, `YYYY-MM-DD`.
     * @return list<DailyMetric>
     */
    public function between(string $location, string $metric, string $from, string $to): array;

    /**
     * The figures of several locations over a range of days.
     *
     * @param  list<string>  $locations  The location resource names.
     * @param  string  $from  The first day, `YYYY-MM-DD`.
     * @param  string  $to  The last day, `YYYY-MM-DD`.
     * @return array<string, array<string, array<string, int>>> Location => metric => day => value; a day with no figure is absent.
     */
    public function range(array $locations, string $from, string $to): array;

    /**
     * Delete the rows stored longer than the retention limit allows. Does nothing with no limit.
     *
     * @param  DateTimeImmutable  $now  When the purge runs.
     * @return int How many rows were deleted.
     */
    public function purge(DateTimeImmutable $now): int;
}
