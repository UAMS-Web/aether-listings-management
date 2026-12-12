<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use DateTimeImmutable;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;

/**
 * Another metric store, with the writes asked of it counted.
 */
final class CountingMetricStore implements MetricStore
{
    public int $saves = 0;

    public int $zeros = 0;

    /** @var list<array<array-key, string>> The days each cover call was given, as it was given. */
    public array $covers = [];

    /** @var list<int> How many locations each range read asked for. */
    public array $ranges = [];

    public function __construct(private readonly MetricStore $store) {}

    public function save(DailyMetric $metric, DateTimeImmutable $now): bool
    {
        $this->saves++;

        return $this->store->save($metric, $now);
    }

    public function zero(string $location, string $metric, string $date): void
    {
        $this->zeros++;
        $this->store->zero($location, $metric, $date);
    }

    public function between(string $location, string $metric, string $from, string $to): array
    {
        return $this->store->between($location, $metric, $from, $to);
    }

    public function range(array $locations, string $from, string $to): array
    {
        $this->ranges[] = count($locations);

        return $this->store->range($locations, $from, $to);
    }

    public function cover(string $listing, array $days, DateTimeImmutable $now): void
    {
        $this->covers[] = $days;
        $this->store->cover($listing, $days, $now);
    }

    public function covered(array $listings, string $from, string $to): array
    {
        return $this->store->covered($listings, $from, $to);
    }

    public function purge(DateTimeImmutable $now): int
    {
        return $this->store->purge($now);
    }
}
