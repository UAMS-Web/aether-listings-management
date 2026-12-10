<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;

/**
 * Daily metrics kept in the host's database.
 */
final class DatabaseMetricStore implements MetricStore
{
    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(DailyMetric $metric, DateTimeImmutable $now): bool
    {
        // A purged row stays out while there is a limit; the limit is read only for a purged one
        if (PurgedCopyRecord::query()->whereKey(CopyHash::metric($metric))->exists() && $this->retention->days() !== null) {
            return false;
        }

        $row = DailyMetricRecord::query()->firstOrNew([
            'location' => $metric->location,
            'metric' => $metric->metric,
            'date' => $metric->date,
        ]);

        // The date a row was first stored never moves
        if (! $row->exists) {
            $row->setAttribute('stored_at', Timestamps::column($now));
        }

        $row->forceFill(['value' => $metric->value])->save();

        return true;
    }

    public function between(string $location, string $metric, string $from, string $to): array
    {
        $rows = DailyMetricRecord::query()
            ->where(['location' => $location, 'metric' => $metric])
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')
            ->get();

        $metrics = [];

        foreach ($rows as $row) {
            $metrics[] = $this->metric($row->getAttributes());
        }

        return $metrics;
    }

    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->retention->days();

        if ($days === null) {
            return 0;
        }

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
