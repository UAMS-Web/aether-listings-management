<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricPlan;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\Performance\SyncMetrics;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * Google's Performance API as the run sees it: each listing answers for the days
 * asked, with a value for the days set here and zero for the others.
 */
final class FakePerformance
{
    /** @var list<string> */
    public array $listings = ['locations/1'];

    /** @var array<string, int> Listing, metric and day, joined by spaces => value. */
    public array $values = [];

    /** @var array<string, HttpResponse> Listing => what it answers instead. */
    public array $answers = [];

    /** @var list<string> Metrics left out of every reply. */
    public array $absentMetrics = [];

    /** @var list<string> Days left out of every reply. */
    public array $absentDays = [];

    /** @var list<array{listing: string, from: string, to: string}> */
    public array $asked = [];

    public FakeTransport $transport;

    public function __construct()
    {
        $this->transport = new FakeTransport(function (string $method, string $url): ?HttpResponse {
            if (str_contains($url, 'oauth2')) {
                return null;
            }

            if (preg_match('#(locations/\d+):fetchMultiDailyMetricsTimeSeries#', $url, $match) !== 1) {
                return FakeTransport::json(['locations' => array_map(static fn (string $name): array => ['name' => $name], $this->listings)]);
            }

            $listing = $match[1];
            $from = self::date($url, 'startDate');
            $to = self::date($url, 'endDate');
            $this->asked[] = ['listing' => $listing, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];

            if (isset($this->answers[$listing])) {
                return $this->answers[$listing];
            }

            $series = [];

            foreach (array_diff(MetricSync::METRICS, $this->absentMetrics) as $metric) {
                $points = [];

                for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                    $key = $day->format('Y-m-d');

                    if (in_array($key, $this->absentDays, true)) {
                        continue;
                    }

                    $value = $this->values[$listing.' '.$metric.' '.$key] ?? 0;
                    $points[] = ['date' => ['year' => (int) $day->format('Y'), 'month' => (int) $day->format('n'), 'day' => (int) $day->format('j')]]
                        + ($value === 0 ? [] : ['value' => (string) $value]);
                }

                $series[] = ['dailyMetric' => $metric, 'timeSeries' => ['datedValues' => $points]];
            }

            return FakeTransport::json(['multiDailyMetricTimeSeries' => [['dailyMetricTimeSeries' => $series]]]);
        });
    }

    private static function date(string $url, string $end): DateTimeImmutable
    {
        $part = static fn (string $name): int => preg_match('/dailyRange\.'.$end.'\.'.$name.'=(\d+)/', $url, $match) === 1 ? (int) $match[1] : 0;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $part('year'), $part('month'), $part('day')), new DateTimeZone('UTC'));
    }
}

function metricSync(): MetricSync
{
    return app(MetricSync::class);
}

/**
 * @param  array<string, bool>  $options
 */
function syncMetrics(array $options = [], int $exit = 0): string
{
    expect(Artisan::call('listings-management:sync-metrics', $options))->toBe($exit);

    return Artisan::output();
}

/**
 * The stored figures of a metric, day => value.
 *
 * @return array<string, int>
 */
function figures(string $metric = 'CALL_CLICKS', string $listing = 'locations/1'): array
{
    $figures = [];

    foreach (app(MetricStore::class)->between($listing, $metric, '2000-01-01', '2100-01-01') as $row) {
        $figures[$row->date] = $row->value;
    }

    return $figures;
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->travelTo('2026-03-10 12:00:00');

    $google = new FakePerformance;
    $this->google = $google;

    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    config()->set('aether-listings-management.silos', ['uams' => ['accounts' => ['provider' => 'accounts/1', 'location' => '']]]);
    // The limit has tests of its own below
    config()->set('aether-listings-management.retention.enabled', false);

    app()->instance(Transport::class, $google->transport);
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return str_ends_with($location, '/9') ? null : ['locationEntryId' => 'entry-1', 'providerEntryId' => null];
        }
    });
    app()->bind(PerformanceGateway::class, static fn (): PerformanceGateway => new PerformanceGateway(app(Client::class), (new Gateways)->budget()));
});

// A mutant can stop a listing from ever being read. This reads a set number, so
// it fails on it before a test that reads to the end can hang.
test('a read of a set number of listings says when none is left', function (): void {
    $this->google->listings = ['locations/1', 'locations/2', 'locations/9'];

    expect(metricSync()->plan())->toEqual(new MetricPlan(2, 1, []))
        ->and(metricSync()->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(metricSync()->read(5, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(array_column(metricSync()->results(), 'status'))->toBe(['done', 'done'])
        ->and(array_column($this->google->asked, 'listing'))->toBe(['locations/1', 'locations/2']);
});

test('the job reads a few listings and puts itself back while there are more', function (): void {
    $this->google->listings = array_map(static fn (int $number): string => 'locations/'.$number, [1, 2, 3, 4, 5, 6]);
    metricSync()->plan();

    $job = (new SyncMetrics)->withFakeQueueInteractions();
    $job->handle(metricSync());
    $job->assertReleased(0);

    expect($this->google->asked)->toHaveCount(5);

    $last = (new SyncMetrics)->withFakeQueueInteractions();
    $last->handle(metricSync());
    $last->assertNotReleased();

    expect($this->google->asked)->toHaveCount(6);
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

test('the daily run starts a week before the last day reached, stores new days and replaces revised ones', function (): void {
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5];
    syncMetrics();

    $this->travelTo('2026-03-11 06:00:00');
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 8, 'locations/1 CALL_CLICKS 2026-03-10' => 1];
    syncMetrics();

    expect(figures())->toBe(['2026-03-08' => 8, '2026-03-10' => 1])
        ->and($this->google->asked[1])->toBe(['listing' => 'locations/1', 'from' => '2026-03-03', 'to' => '2026-03-10']);
});

test('a run after missed days starts from the last day reached', function (): void {
    syncMetrics();

    $this->travelTo('2026-04-20 06:00:00');
    syncMetrics();

    expect($this->google->asked[1])->toBe(['listing' => 'locations/1', 'from' => '2026-03-03', 'to' => '2026-04-19']);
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
        ->and(figures('WEBSITE_CLICKS'))->toBe(['2026-03-10' => 4])
        ->and(metricSync()->results()[0]['status'])->toBe('incomplete')
        ->and(metricSync()->results()[0]['readThrough'])->toStartWith('2026-03-09')
        ->and(metricSync()->results()[0]['reason'])->toContain('Google left out days of ', 'CALL_CLICKS');
})->with([
    'a metric' => ['absentMetrics', 'CALL_CLICKS'],
    'a day' => ['absentDays', '2026-03-08'],
]);

test('a refused listing is recorded with the reason, and the next one is read', function (): void {
    $this->google->listings = ['locations/1', 'locations/2'];
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    $log = Log::spy();

    expect(syncMetrics())->toContain('The metrics run is queued.')
        ->and(array_column(metricSync()->results(), 'status'))->toBe(['failed', 'done'])
        ->and(metricSync()->results()[0]['reason'])->toBe('Google API GET failed (403): No access')
        ->and(syncMetrics(['--report' => true]))->toContain('locations/1', 'failed', 'No access', 'Read through');

    $log->shouldHaveReceived('info')->with('The metrics run finished.', ['listings' => 2])->once();
    $log->shouldHaveReceived('warning')->with('The metrics of locations/1 are failed: Google API GET failed (403): No access')->once();
    $log->shouldHaveReceived('warning')->once();
});

test('a slowed read keeps the listing to be read and the job waits', function (string $message, int $delay): void {
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => $message]], 429);
    metricSync()->plan();
    $log = Log::spy();

    $job = (new SyncMetrics)->withFakeQueueInteractions();
    $job->handle(metricSync());
    $job->assertReleased($delay);

    expect(metricSync()->results()[0]['status'])->toBe('pending');
    $log->shouldHaveReceived('warning')->with('The metrics run is waiting: Google API GET failed (429): '.$message)->once();
    $log->shouldNotHaveReceived('info');

    unset($this->google->answers['locations/1']);
    syncMetrics();

    expect(metricSync()->results()[0]['status'])->toBe('done');
})->with([
    'a limit by the minute' => ['Slow down', 300],
    'a limit by the day' => ['Quota exceeded for requests per day', 3600],
]);

test('a queue that runs the job at once reports a read it cannot make', function (): void {
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);

    expect(syncMetrics(exit: 1))->toContain('Quota exceeded for requests per day')
        ->not->toContain('The metrics run is queued.');
});

test('a read that gets no answer keeps the listing to be read', function (): void {
    $this->google->answers['locations/1'] = new HttpResponse(0, '');
    metricSync()->plan();

    expect(fn (): bool => metricSync()->read(1, now()->toDateTimeImmutable()))->toThrow(UnavailableException::class)
        ->and(metricSync()->results()[0]['status'])->toBe('pending');
});

test('a listing no longer synced is forgotten, unless its account group is refused', function (): void {
    $this->google->listings = ['locations/1', 'locations/2'];
    syncMetrics();

    $this->google->listings = ['locations/2'];
    metricSync()->plan();

    expect(array_column(metricSync()->results(), 'listing'))->toBe(['locations/2']);

    app()->instance(Transport::class, new FakeTransport(static fn (string $method, string $url): ?HttpResponse => str_contains($url, 'oauth2') ? null : FakeTransport::json(['error' => ['message' => 'No access']], 403)));
    app()->forgetInstance(Client::class);
    Queue::fake();

    expect(syncMetrics(exit: 1))->toContain('The listings of accounts/1 could not be read: Google API GET failed (403): No access', 'Listings to read: 0.')
        ->and(array_column(metricSync()->results(), 'listing'))->toBe(['locations/2'])
        ->and(MetricSyncRecord::query()->value('read_through'))->not->toBeNull();
    Queue::assertNothingPushed();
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

test('the command names what the site has not bound', function (string $contract): void {
    app()->offsetUnset($contract);

    expect(syncMetrics(exit: 1))->toContain('The site has not bound '.$contract.', so no metrics can be read.');
})->with([Transport::class, ReviewListingLookup::class]);

test('the run is scheduled daily on a site that supplies what it needs', function (): void {
    $event = collect(app(Schedule::class)->events())->first(static fn ($event): bool => str_contains((string) $event->command, 'listings-management:sync-metrics'));

    if (! $event instanceof Event) {
        throw new RuntimeException('The metrics run is not scheduled.');
    }

    expect($event->expression)->toBe('0 6 * * *')
        ->and($event->filtersPass(app()))->toBeTrue();

    app()->offsetUnset(ReviewListingLookup::class);

    expect($event->filtersPass(app()))->toBeFalse();
});

test('a lock left behind does not stop a queue that runs the job at once', function (): void {
    $guard = (new SyncMetrics)->middleware()[0];
    Cache::lock($guard->getLockKey(new SyncMetrics), 900)->get();

    syncMetrics();

    expect(metricSync()->results()[0]['status'])->toBe('done')
        ->and($guard->releaseAfter)->toBe(60)
        ->and($guard->expiresAfter)->toBe(900);
});

test('a job outlasts the read retries and gives up after repeated failures', function (): void {
    $setting = static fn (string $attribute): mixed => new ReflectionClass(SyncMetrics::class)->getAttributes($attribute)[0]->getArguments()[0];

    expect([$setting(Backoff::class), $setting(MaxExceptions::class), $setting(Timeout::class), $setting(Tries::class)])->toBe([60, 5, 300, 0])
        ->and([SyncMetrics::LISTINGS, SyncMetrics::SLOW_DOWN, SyncMetrics::QUOTA_USED])->toBe([5, 300, 3600]);
});

test('what the site has bound is left in place', function (): void {
    $gateway = (new Gateways)->client($this->google->transport);
    $performance = new PerformanceGateway($gateway);
    app()->instance(PerformanceGateway::class, $performance);

    $provider = app()->getProvider(ServiceProvider::class);

    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('The add-on is not registered.');
    }

    $provider->bootAddon();

    expect(app(PerformanceGateway::class))->toBe($performance);
});
