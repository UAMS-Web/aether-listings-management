<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use UAMSWeb\Aether\People\ListingsManagement\Storage\CopyHash;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;

/**
 * What every metric store does, run against the in-memory and database stores.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/MetricStoreTest.php
 */
/**
 * Build the store under test.
 *
 * @param  string  $class  The store's class name.
 * @param  FixedRetention  $retention  The limit it applies.
 */
function metricStore(string $class, FixedRetention $retention): MetricStore
{
    $store = new $class($retention);
    if (! $store instanceof MetricStore) {
        throw new RuntimeException("{$class} is not a metric store.");
    }

    return $store;
}

beforeEach(function (): void {
    Artisan::call('migrate');
});

dataset('metric stores', [
    'in memory' => [InMemoryMetricStore::class],
    'database' => [DatabaseMetricStore::class],
]);

function day(string $day): DateTimeImmutable
{
    return new DateTimeImmutable($day, new DateTimeZone('UTC'));
}

function metric(string $date = '2026-01-02', int $value = 7, string $metric = 'CALL_CLICKS', string $location = 'locations/1'): DailyMetric
{
    return new DailyMetric($location, $metric, $date, $value);
}

it('returns one location and metric over a range of days, oldest first', function (string $class): void {
    $store = metricStore($class, new FixedRetention);

    foreach ([
        metric('2026-01-03'),
        metric('2026-01-01'),
        metric('2026-01-02'),
        metric('2025-12-31'),
        metric('2026-01-04'),
        metric(metric: 'WEBSITE_CLICKS'),
        metric(location: 'locations/2'),
    ] as $row) {
        expect($store->save($row, day('2026-01-05')))->toBeTrue();
    }

    expect($store->between('locations/1', 'CALL_CLICKS', '2026-01-01', '2026-01-03'))
        ->toEqual([metric('2026-01-01'), metric('2026-01-02'), metric('2026-01-03')]);
})->with('metric stores');

it('replaces a revised value and keeps the date it was first stored', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));
    $store->save(metric(value: 7), day('2026-01-03'));
    $store->save(metric(value: 9), day('2026-01-20'));

    expect($store->between('locations/1', 'CALL_CLICKS', '2026-01-02', '2026-01-02'))->toEqual([metric(value: 9)])
        ->and($store->purge(day('2026-02-02')))->toBe(1);
})->with('metric stores');

it('purges what was first stored the limit ago and refuses it afterwards', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = metricStore($class, $retention);
    $store->save(metric('2026-01-01'), day('2026-01-01 00:00:00'));
    $store->save(metric('2026-01-02'), day('2026-01-01 00:00:01'));

    expect($store->purge(day('2026-01-31 00:00:00')))->toBe(1)
        ->and($store->between('locations/1', 'CALL_CLICKS', '2026-01-01', '2026-01-02'))->toEqual([metric('2026-01-02')])
        ->and($store->save(metric('2026-01-01', value: 8), day('2026-02-01')))->toBeFalse()
        ->and($store->save(metric('2026-01-03'), day('2026-02-01')))->toBeTrue();

    $retention->limit = null;

    expect($store->save(metric('2026-01-01'), day('2026-02-01')))->toBeTrue()
        ->and($store->purge(day('2030-01-01')))->toBe(0);
})->with('metric stores');

it('drops one figure for a zero and keeps its first stored date', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));
    $others = [metric('2026-01-01'), metric(metric: 'WEBSITE_CLICKS'), metric(location: 'locations/2')];

    foreach ([metric(), ...$others] as $row) {
        $store->save($row, day('2026-01-03'));
    }

    $store->zero('locations/1', 'CALL_CLICKS', '2026-01-02');
    $store->zero('locations/1', 'CALL_CLICKS', '2026-01-09');

    expect($store->between('locations/1', 'CALL_CLICKS', '2026-01-01', '2026-01-09'))->toEqual([metric('2026-01-01')])
        ->and($store->between('locations/1', 'WEBSITE_CLICKS', '2026-01-02', '2026-01-02'))->toHaveCount(1)
        ->and($store->between('locations/2', 'CALL_CLICKS', '2026-01-02', '2026-01-02'))->toHaveCount(1);

    $store->save(metric(value: 9), day('2026-01-20'));

    expect($store->between('locations/1', 'CALL_CLICKS', '2026-01-02', '2026-01-02'))->toEqual([metric(value: 9)])
        ->and($store->purge(day('2026-02-02')))->toBe(4);
})->with('metric stores');

it('returns the figures of several locations over a range, by location, metric and day', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));

    foreach ([
        metric('2026-01-01', 1),
        metric('2026-01-02', 2),
        metric('2026-01-03', 4, 'WEBSITE_CLICKS'),
        metric('2026-01-02', 8, location: 'locations/2'),
        metric('2026-01-01', 3, location: 'locations/2'),
        metric('2026-01-02', 16, location: 'locations/3'),
        metric('2025-12-31', 32),
        metric('2026-01-04', 64),
    ] as $row) {
        $store->save($row, day('2026-01-05'));
    }

    $store->zero('locations/1', 'CALL_CLICKS', '2026-01-01');

    expect($store->range(['locations/1', 'locations/2'], '2026-01-01', '2026-01-03'))->toEqual([
        'locations/1' => ['CALL_CLICKS' => ['2026-01-02' => 2], 'WEBSITE_CLICKS' => ['2026-01-03' => 4]],
        'locations/2' => ['CALL_CLICKS' => ['2026-01-01' => 3, '2026-01-02' => 8]],
    ])
        ->and($store->range([], '2026-01-01', '2026-01-03'))->toBe([])
        ->and($store->range(['locations/9'], '2026-01-01', '2026-01-03'))->toBe([]);
})->with('metric stores');

it('is bound to the database store when performance is on', function (): void {
    expect(app(MetricStore::class))->toBeInstanceOf(DatabaseMetricStore::class);
});

it('updates a copy stored again while there was no limit, once the limit is back', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = metricStore($class, $retention);
    $store->save(metric(), day('2026-01-01'));
    $store->purge(day('2026-03-01'));

    $retention->limit = null;
    $store->save(metric(), day('2026-03-02'));
    $retention->limit = 30;

    expect($store->save(metric(), day('2026-03-03')))->toBeTrue();
})->with('metric stores');

it('purges nothing for a day count older than any date', function (string $class): void {
    $store = metricStore($class, new FixedRetention(PHP_INT_MAX));
    $store->save(metric(), day('2026-01-01'));

    expect($store->purge(day('2026-03-01')))->toBe(0);
})->with('metric stores');

it('refuses a copy the purge blocked while it was being saved', function (): void {
    $hash = CopyHash::metric(metric());

    // What a purge committing between the lookup and the insert leaves behind
    DailyMetricRecord::creating(function () use ($hash): void {
        PurgedCopyRecord::query()->insertOrIgnore(['hash' => $hash, 'purged_at' => '2026-01-01 00:00:00']);
    });

    expect(new DatabaseMetricStore(new FixedRetention)->save(metric(), day('2026-01-05')))->toBeFalse()
        ->and(DailyMetricRecord::query()->count())->toBe(0);
});

it('reads the figures of many locations in queries of 500 locations each', function (int $count, int $queries): void {
    $store = metricStore(DatabaseMetricStore::class, new FixedRetention(30));
    $locations = array_map(static fn (int $number): string => 'locations/'.$number, range(1, $count));
    DB::connection()->enableQueryLog();
    $store->range($locations, '2026-01-01', '2026-01-03');
    $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'listings_daily_metrics'));

    expect(count($reads))->toBe($queries);
})->with([[1000, 2], [1002, 3], [1, 1]]);

it('records the days a listing was answered for, and returns them by listing within a range', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));
    $store->cover('locations/1', ['2026-01-01', '2026-01-02', '2026-01-09'], day('2026-01-10'));
    $store->cover('locations/2', ['2026-01-02'], day('2026-01-10'));
    $store->cover('locations/1', ['2026-01-02'], day('2026-01-20'));

    expect($store->covered(['locations/1', 'locations/2', 'locations/3'], '2026-01-02', '2026-01-08'))->toBe(['locations/1' => ['2026-01-02' => true], 'locations/2' => ['2026-01-02' => true]])
        ->and($store->covered(['locations/3'], '2026-01-01', '2026-01-31'))->toBe([])
        ->and($store->covered([], '2026-01-01', '2026-01-31'))->toBe([]);
})->with('metric stores');

/**
 * The days a store covers for the first location in January, sorted.
 *
 * @return list<string>
 */
function coveredDays(MetricStore $store): array
{
    $days = array_keys($store->covered(['locations/1'], '2026-01-01', '2026-01-31')['locations/1'] ?? []);
    sort($days);

    return $days;
}

it('purges covered days with the figures and refuses them afterwards, as it refuses a purged figure', function (string $class): void {
    $retention = new FixedRetention(30);
    $store = metricStore($class, $retention);
    $store->cover('locations/1', ['2026-01-01'], day('2026-01-01 00:00:00'));
    $store->cover('locations/1', ['2026-01-02'], day('2026-02-01 00:00:00'));

    $store->purge(day('2026-01-31 00:00:00'));

    expect(coveredDays($store))->toBe(['2026-01-02']);

    $store->cover('locations/1', ['2026-01-01', '2026-01-03'], day('2026-02-01 00:00:00'));

    expect(coveredDays($store))->toBe(['2026-01-02', '2026-01-03']);

    $retention->limit = null;
    $store->cover('locations/1', ['2026-01-01'], day('2026-02-02 00:00:00'));

    expect(coveredDays($store))->toBe(['2026-01-01', '2026-01-02', '2026-01-03']);
})->with('metric stores');

it('includes both ends of the range of covered days', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));
    $store->cover('locations/1', ['2026-01-01', '2026-01-09'], day('2026-01-10'));

    expect($store->covered(['locations/1'], '2026-01-01', '2026-01-01'))->toBe(['locations/1' => ['2026-01-01' => true]])
        ->and($store->covered(['locations/1'], '2026-01-09', '2026-01-09'))->toBe(['locations/1' => ['2026-01-09' => true]]);
})->with('metric stores');

it('keeps the time a day was first covered, so covering it again does not delay its purge', function (string $class): void {
    $store = metricStore($class, new FixedRetention(30));
    $store->cover('locations/1', ['2026-01-01'], day('2026-01-01 00:00:00'));
    $store->cover('locations/1', ['2026-01-01'], day('2026-02-01 00:00:00'));

    $store->purge(day('2026-01-31 00:00:00'));

    expect(coveredDays($store))->toBe([]);
})->with('metric stores');

it('reads the covered days of many listings in queries of 500 listings each', function (int $count, int $queries): void {
    $store = metricStore(DatabaseMetricStore::class, new FixedRetention(30));
    $listings = array_map(static fn (int $number): string => 'locations/'.$number, range(1, $count));
    DB::connection()->enableQueryLog();
    $store->covered($listings, '2026-01-01', '2026-01-03');
    $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'listings_metric_coverage'));

    expect(count($reads))->toBe($queries);
})->with([[1000, 2], [1002, 3], [1, 1]]);
