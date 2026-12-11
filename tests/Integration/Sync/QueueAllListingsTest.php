<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncQueue;
use UAMSWeb\Aether\People\ListingsManagement\Listings\QueueAllListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * Queue every location and provider, spaced out.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/QueueAllListingsTest.php
 */
covers(QueueAllListings::class, ListingSyncQueue::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::collections('pages');
    config()->set('queue.default', 'database');
    Bus::fake([SyncListingEntry::class]);

    foreach (['a', 'b', 'c', 'd', 'e'] as $slug) {
        ListingContent::entry('clinical_locations', $slug);
    }

    ListingContent::entry('clinical_locations', 'draft', published: false);
    ListingContent::entry('people', 'jane');
    ListingContent::entry('pages', 'about');
});

/** @return list<array{string, mixed}> Each queued job's entry and delay, in the order queued. */
function queuedSchedule(): array
{
    $jobs = [];

    foreach (Bus::dispatched(SyncListingEntry::class) as $job) {
        if ($job instanceof SyncListingEntry) {
            $jobs[] = [$job->entryId, $job->delay];
        }
    }

    return $jobs;
}

it('queues every published location and provider, no more than the configured number in any minute', function (mixed $perMinute, int $spacing): void {
    config()->set('aether-listings-management.sync.per_minute', $perMinute);

    expect(app(QueueAllListings::class)->queue())->toBe(6);

    $jobs = queuedSchedule();
    $delays = array_map(static fn (mixed $delay): int => is_int($delay) ? $delay : -1, array_column($jobs, 1));
    $allowed = is_numeric($perMinute) && $perMinute > 0 ? (int) $perMinute : QueueAllListings::PER_MINUTE;

    expect(array_column($jobs, 0))->toBe(['clinical_locations-a', 'clinical_locations-b', 'clinical_locations-c', 'clinical_locations-d', 'clinical_locations-e', 'people-jane'])
        ->and($delays)->toBe(array_map(static fn (int $position): int => $position * $spacing, range(0, 5)));

    foreach ($delays as $start) {
        expect(count(array_filter($delays, static fn (int $delay): bool => $delay >= $start && $delay < $start + 60)))->toBeLessThanOrEqual($allowed);
    }
})->with([
    'the default' => [null, 15],
    'as shipped' => [4, 15],
    'from the environment' => ['2', 30],
    'one that does not divide a minute' => [7, 9],
    'one a minute' => [1, 60],
    'more than one a second' => [90, 1],
    'none' => [0, 15],
    'less than none' => [-3, 15],
]);

it('queues nothing with every silo off', function (): void {
    config()->set('aether-listings-management.modes', ['uams' => 'off']);

    expect(app(QueueAllListings::class)->queue())->toBe(0)
        ->and(queuedSchedule())->toBe([]);
});

it('reads the mode of a silo with a numeric name', function (): void {
    config()->set('aether-listings-management.silos', ['2' => []]);
    config()->set('aether-listings-management.modes', ['2' => 'live']);

    expect(app(QueueAllListings::class)->queue())->toBe(6);
});

it('says there is no queue to put them on', function (): void {
    config()->set('queue.default', 'sync');

    expect(app(QueueAllListings::class)->queue())->toBeNull()
        ->and(queuedSchedule())->toBe([]);
});
