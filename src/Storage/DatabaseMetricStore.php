<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricCoverageRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;

/**
 * Daily metrics kept in the host's database.
 */
final class DatabaseMetricStore implements MetricStore
{
    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(DailyMetric $metric, DateTimeImmutable $now): bool
    {
        $row = DailyMetricRecord::query()->firstOrNew([
            'location' => $metric->location,
            'metric' => $metric->metric,
            'date' => $metric->date,
        ]);

        $new = ! $row->exists;

        // The date a row was first stored never moves
        if ($new) {
            $row->setAttribute('stored_at', Timestamps::column($now));
        }

        return $row->getConnection()->transaction(function () use ($row, $metric, $new): bool {
            $row->forceFill(['value' => $metric->value])->save();

            // A purged row stays out while there is a limit. Looked up after the insert, so
            // a purge that ran meanwhile is seen, and the limit is read only for a purged one
            if ($new && PurgedCopyRecord::query()->whereKey(CopyHash::metric($metric))->sharedLock()->exists() && $this->retention->days() !== null) {
                $row->delete();

                return false;
            }

            return true;
        });
    }

    public function zero(string $location, string $metric, string $date): void
    {
        // The row stays, empty, so its first stored date still expires it
        DailyMetricRecord::query()
            ->where(['location' => $location, 'metric' => $metric, 'date' => $date])
            ->update(['value' => null]);
    }

    public function between(string $location, string $metric, string $from, string $to): array
    {
        $rows = DailyMetricRecord::query()
            ->where(['location' => $location, 'metric' => $metric])
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('value')
            ->orderBy('date')
            ->get();

        $metrics = [];

        foreach ($rows as $row) {
            $metrics[] = $this->metric($row->getAttributes());
        }

        return $metrics;
    }

    public function range(array $locations, string $from, string $to): array
    {
        $found = [];

        // Chunked by location so a long list stays inside a database's bound-parameter limit
        foreach (array_chunk($locations, 500) as $chunk) {
            $rows = DailyMetricRecord::query()
                ->whereIn('location', $chunk)
                ->whereBetween('date', [$from, $to])
                ->whereNotNull('value')
                ->toBase()
                ->get(['location', 'metric', 'date', 'value']);

            foreach ($rows as $row) {
                $metric = $this->metric((array) $row);
                $found[$metric->location][$metric->metric][$metric->date] = $metric->value;
            }
        }

        return $found;
    }

    public function cover(string $listing, array $days, DateTimeImmutable $now): void
    {
        $limited = $this->retention->days() !== null;

        foreach ($days as $day) {
            $hash = CopyHash::coverage($listing, $day);

            // A purged day stays out while there is a limit, as a purged figure does
            if ($limited && PurgedCopyRecord::query()->whereKey($hash)->exists()) {
                continue;
            }

            MetricCoverageRecord::query()->firstOrCreate(['listing' => $listing, 'date' => $day], ['stored_at' => Timestamps::column($now)]);
        }
    }

    public function covered(array $listings, string $from, string $to): array
    {
        $found = [];

        foreach (array_chunk($listings, 500) as $chunk) {
            $rows = MetricCoverageRecord::query()
                ->whereIn('listing', $chunk)
                ->whereBetween('date', [$from, $to])
                ->toBase()
                ->get(['listing', 'date']);

            foreach ($rows as $row) {
                $found[Values::str($row->listing)][Values::str($row->date)] = true;
            }
        }

        return $found;
    }

    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->retention->days();

        if ($days === null) {
            return 0;
        }

        MetricCoverageRecord::query()
            ->where('stored_at', '<=', Timestamps::cutoff($now, $days))
            ->eachById(function (MetricCoverageRecord $row) use ($now): void {
                $row->getConnection()->transaction(function () use ($row, $now): void {
                    PurgedCopyRecord::query()->insertOrIgnore([
                        'hash' => CopyHash::coverage(Values::str($row->getAttribute('listing')), Values::str($row->getAttribute('date'))),
                        'purged_at' => Timestamps::column($now),
                    ]);
                    $row->delete();
                });
            });

        $count = 0;

        DailyMetricRecord::query()
            ->where('stored_at', '<=', Timestamps::cutoff($now, $days))
            ->eachById(function (DailyMetricRecord $row) use ($now, &$count): void {
                // Block the row and delete it together, so neither happens alone
                $row->getConnection()->transaction(function () use ($row, $now): void {
                    PurgedCopyRecord::query()->insertOrIgnore([
                        'hash' => CopyHash::metric($this->metric($row->getAttributes())),
                        'purged_at' => Timestamps::column($now),
                    ]);
                    $row->delete();
                });
                $count++;
            });

        return $count;
    }

    /**
     * A table row as a metric.
     *
     * @param  array<array-key, mixed>  $row  The row's columns.
     */
    private function metric(array $row): DailyMetric
    {
        return new DailyMetric(
            Values::str($row['location'] ?? null),
            Values::str($row['metric'] ?? null),
            Values::str($row['date'] ?? null),
            (int) Values::str($row['value'] ?? null),
        );
    }
}
