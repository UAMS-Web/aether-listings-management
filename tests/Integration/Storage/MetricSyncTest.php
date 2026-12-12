<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\CountingMetricStore;

/**
 * What the metrics run asks Google for, and what it stores of the answer.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/MetricSyncTest.php
 */
beforeEach(function (): void {
    $this->google = bootMetricSync();
});

test('the ten current metrics are asked for in one call', function (): void {
    metricSync()->plan();
    metricSync()->read(1, now()->toDateTimeImmutable());

    $url = $this->google->urls[0];
    preg_match_all('/dailyMetrics=([A-Z_]+)/', $url, $asked);

    expect($asked[1])->toBe([
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
        'BUSINESS_DIRECTION_REQUESTS',
        'CALL_CLICKS',
        'WEBSITE_CLICKS',
        'MESSAGING_CLICKS',
        'BUSINESS_BOOKINGS',
        'BUSINESS_FOOD_MENU_CLICKS',
    ]);
});

test('yesterday is the day before the UTC date, wherever the clock is', function (): void {
    metricSync()->plan();
    metricSync()->read(1, new DateTimeImmutable('2026-03-10 20:00', new DateTimeZone('America/Chicago')));

    expect($this->google->asked[0]['to'])->toBe('2026-03-10');
});

test('reading the same figures again saves nothing', function (): void {
    $saves = new CountingMetricStore(app(MetricStore::class));
    app()->instance(MetricStore::class, $saves);
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-09' => 2];

    foreach ([1, 2] as $run) {
        metricSync()->plan();
        MetricSyncRecord::query()->update(['read_through' => '2026-03-09']);
        metricSync()->read($run, now()->toDateTimeImmutable());
    }

    expect($saves->saves)->toBe(1);
});

test('a backfill stores each figure Google returns, and repeating it adds nothing', function (): void {
    $this->google->values = [
        'locations/1 CALL_CLICKS 2025-01-15' => 3,
        'locations/1 CALL_CLICKS 2026-03-09' => 5,
        'locations/1 WEBSITE_CLICKS 2026-03-01' => 2,
    ];

    expect(syncMetrics())->toContain('Listings to read: 1. Left out as not synced: 0.', 'The metrics run is queued.')
        ->and(figures())->toBe(['2025-01-15' => 3, '2026-03-09' => 5])
        ->and(figures('WEBSITE_CLICKS'))->toBe(['2026-03-01' => 2])
        ->and($this->google->asked)->toBe([['listing' => 'locations/1', 'from' => '2021-03-09', 'to' => '2026-03-09']]);

    syncMetrics(['--backfill' => true]);

    expect(DailyMetricRecord::query()->count())->toBe(3)
        ->and($this->google->asked[1]['from'])->toBe('2021-03-09');
});

test('the daily run starts two weeks before the last day reached, stores new days and replaces revised ones', function (): void {
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();

    $this->travelTo('2026-03-11 06:00:00');
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 8, 'locations/1 CALL_CLICKS 2026-03-10' => 1];
    syncMetrics();

    expect(figures())->toBe(['2026-03-08' => 8, '2026-03-10' => 1])
        ->and($this->google->asked[1])->toBe(['listing' => 'locations/1', 'from' => '2026-02-24', 'to' => '2026-03-10']);
});

test('a run after missed days starts from the last day reached', function (): void {
    syncMetrics();

    $this->travelTo('2026-04-20 06:00:00');
    syncMetrics();

    expect($this->google->asked[1])->toBe(['listing' => 'locations/1', 'from' => '2026-02-24', 'to' => '2026-04-19']);
});

test('a day that reads as zero drops the saved figure, and repeating it changes nothing', function (): void {
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();
    $this->google->values = [];
    syncMetrics();
    syncMetrics();

    expect(figures())->toBe([])
        ->and(DailyMetricRecord::query()->whereNotNull('value')->count())->toBe(0)
        ->and(DailyMetricRecord::query()->count())->toBe(1);
});

test('a zero older than Google keeps does not erase what was stored', function (string $day, array $kept): void {
    $this->google->values = ['locations/1 CALL_CLICKS '.$day => 5];
    syncMetrics();
    $this->google->values = [];
    syncMetrics(['--backfill' => true]);

    expect(figures())->toBe($kept);
})->with([
    'the oldest day a zero is believed' => ['2024-10-09', []],
    'the day before it' => ['2024-10-08', ['2024-10-08' => 5]],
]);

test('what Google leaves out is kept, and the listing is read again from the same place', function (string $property, string $left): void {
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();

    $this->travelTo('2026-03-11 06:00:00');
    $this->google->{$property} = [$left];
    $this->google->values['locations/1 WEBSITE_CLICKS 2026-03-10'] = 4;
    syncMetrics();

    expect(figures())->toBe(['2026-03-08' => 5])
        ->and(metricSync()->results()[0]['reason'])->toStartWith('Google left out days of ')
        ->and(figures('WEBSITE_CLICKS'))->toBe(['2026-03-10' => 4])
        ->and(metricSync()->results()[0]['status'])->toBe('incomplete')
        ->and(metricSync()->results()[0]['readThrough'])->toStartWith('2026-03-09')
        ->and(metricSync()->results()[0]['reason'])->toContain('Google left out days of ', 'CALL_CLICKS');
})->with([
    'a metric' => ['absentMetrics', 'CALL_CLICKS'],
    'a day' => ['absentDays', '2026-03-08'],
]);

test('a reply without the last day asked for leaves the listing to be read again', function (): void {
    $this->google->absentDays = ['2026-03-09'];
    syncMetrics();

    expect(metricSync()->results()[0]['status'])->toBe('incomplete');
});

test('a figure that comes back keeps its first retention date', function (): void {
    config()->set('aether-listings-management.retention.enabled', true);
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();

    $this->travelTo('2026-03-20 06:00:00');
    $this->google->values = [];
    syncMetrics(['--backfill' => true]);
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 6];
    syncMetrics(['--backfill' => true]);

    expect(figures())->toBe(['2026-03-08' => 6]);

    // 31 days after the first save, 21 after the figure came back
    $this->travelTo('2026-04-10 12:00:00');
    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(figures())->toBe([]);

    syncMetrics(['--backfill' => true]);

    expect(figures())->toBe([]);
});

test('planning records the entries each listing belongs to and keeps them across a run', function (): void {
    metricSync()->plan();

    expect(MetricSyncRecord::query()->value('location_entry_id'))->toBe('entry-1')
        ->and(MetricSyncRecord::query()->value('provider_entry_id'))->toBeNull();

    MetricSyncRecord::query()->update(['location_entry_id' => 'old']);
    metricSync()->plan();

    expect(MetricSyncRecord::query()->value('location_entry_id'))->toBe('entry-1');
});

test('planning records the account, the entries of both kinds and a clean state for each listing', function (): void {
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return str_ends_with($location, '/9') ? null : ['locationEntryId' => 'entry-1', 'providerEntryId' => 'person-1'];
        }
    });
    metricSync()->plan();
    $row = MetricSyncRecord::query()->firstOrFail()->getAttributes();

    expect([$row['account'], $row['status'], $row['reason'], $row['location_entry_id'], $row['provider_entry_id']])->toBe(['accounts/1', 'pending', null, 'entry-1', 'person-1']);
});

test('a day is covered where Google answered every metric for it, a zero day included', function (): void {
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();

    $covered = app(MetricStore::class)->covered(['locations/1'], '2021-03-09', '2026-03-09')['locations/1'] ?? [];

    expect($covered)->toHaveKeys(['2021-03-09', '2026-03-07', '2026-03-08', '2026-03-09'])
        ->and(figures())->toBe(['2026-03-08' => 5])
        ->and(app(MetricStore::class)->covered(['locations/2'], '2021-03-09', '2026-03-09'))->toBe([]);
});

test('a day Google left out is not covered, and a metric left out covers no day', function (string $property, string $left, array $kept): void {
    $this->google->{$property} = [$left];
    syncMetrics();

    $covered = array_keys(app(MetricStore::class)->covered(['locations/1'], '2026-03-01', '2026-03-09')['locations/1'] ?? []);

    expect($covered)->toBe($kept);
})->with([
    'a day' => ['absentDays', '2026-03-08', ['2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06', '2026-03-07', '2026-03-09']],
    'a metric' => ['absentMetrics', 'CALL_CLICKS', []],
]);

test('the covered days are handed to the store as a list, whichever day Google left out', function (): void {
    $counting = new CountingMetricStore(app(MetricStore::class));
    app()->instance(MetricStore::class, $counting);
    $this->google->absentDays = ['2026-03-01'];
    syncMetrics();

    expect($counting->covers)->not->toBe([])
        ->and(array_filter($counting->covers, static fn (array $days): bool => ! array_is_list($days)))->toBe([]);
});
