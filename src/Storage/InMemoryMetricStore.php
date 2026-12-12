<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * A metric store that lasts as long as the object does, for tests.
 */
final class InMemoryMetricStore implements MetricStore
{
    /** @var array<string, array{metric: DailyMetric, storedAt: string, zero: bool}> Rows by their hash; a zero one holds no figure. */
    private array $rows = [];

    /** @var list<string> Hashes of purged rows. */
    private array $purged = [];

    /** @var array<string, array{listing: string, day: string, storedAt: string}> Covered days by their hash. */
    private array $covers = [];

    /** @var list<string> Hashes of purged covered days. */
    private array $purgedCovers = [];

    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(DailyMetric $metric, DateTimeImmutable $now): bool
    {
        $hash = CopyHash::metric($metric);

        // A purged row stays out while there is a limit, unless it was stored again while there was none
        if (! isset($this->rows[$hash]) && in_array($hash, $this->purged, true) && $this->retention->days() !== null) {
            return false;
        }

        $this->rows[$hash] = [
            'metric' => $metric,
            'storedAt' => $this->rows[$hash]['storedAt'] ?? Timestamps::text($now),
            'zero' => false,
        ];

        return true;
    }

    public function zero(string $location, string $metric, string $date): void
    {
        $hash = CopyHash::metricAt($location, $metric, $date);

        if (isset($this->rows[$hash])) {
            $this->rows[$hash]['zero'] = true;
        }
    }

    public function between(string $location, string $metric, string $from, string $to): array
    {
        $found = [];

        foreach ($this->rows as ['metric' => $row, 'zero' => $zero]) {
            if (! $zero && $row->location === $location && $row->metric === $metric && $row->date >= $from && $row->date <= $to) {
                $found[$row->date] = $row;
            }
        }

        ksort($found);

        return array_values($found);
    }

    public function range(array $locations, string $from, string $to): array
    {
        $found = [];

        foreach ($this->rows as ['metric' => $row, 'zero' => $zero]) {
            if (! $zero && in_array($row->location, $locations, true) && $row->date >= $from && $row->date <= $to) {
                $found[$row->location][$row->metric][$row->date] = $row->value;
            }
        }

        return $found;
    }

    public function cover(string $listing, array $days, DateTimeImmutable $now): void
    {
        foreach ($days as $day) {
            $hash = CopyHash::coverage($listing, $day);

            if (! isset($this->covers[$hash]) && in_array($hash, $this->purgedCovers, true) && $this->retention->days() !== null) {
                continue;
            }

            $this->covers[$hash] = ['listing' => $listing, 'day' => $day, 'storedAt' => $this->covers[$hash]['storedAt'] ?? Timestamps::text($now)];
        }
    }

    public function covered(array $listings, string $from, string $to): array
    {
        $found = [];

        foreach ($this->covers as ['listing' => $listing, 'day' => $day]) {
            if (in_array($listing, $listings, true) && $day >= $from && $day <= $to) {
                $found[$listing][$day] = true;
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

        $cutoff = Timestamps::cutoff($now, $days);
        $count = 0;

        foreach ($this->covers as $hash => $cover) {
            if ($cover['storedAt'] <= $cutoff) {
                $this->purgedCovers[] = $hash;
                unset($this->covers[$hash]);
            }
        }

        foreach ($this->rows as $hash => $row) {
            if ($row['storedAt'] <= $cutoff) {
                $this->purged[] = $hash;
                unset($this->rows[$hash]);
                $count++;
            }
        }

        return $count;
    }
}
