<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricPlan;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\Performance\SyncMetrics;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\DailyMetricRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\CountingMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;

/**
 * The metrics run: its command, its queued job and what it does with a refusal.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/MetricRunTest.php
 */
beforeEach(function (): void {
    $this->google = bootMetricSync();
});

// A mutant can stop a listing from ever being read, or have a short read write
// years of rows. These come first and read a set number, so they fail on it
// before a test that reads to the end can hang.
test('a read from a day already reached stores what changed and finishes the listing', function (): void {
    $store = app(MetricStore::class);
    $this->google->values = ['locations/1 CALL_CLICKS 2026-03-08' => 5, 'locations/1 CALL_CLICKS 2026-03-09' => 2];
    $store->save(new DailyMetric('locations/1', 'CALL_CLICKS', '2026-03-07', 4), now()->toDateTimeImmutable());
    $writes = new CountingMetricStore($store);
    app()->instance(MetricStore::class, $writes);
    metricSync()->plan();
    MetricSyncRecord::query()->update(['read_through' => '2026-03-08']);

    expect(metricSync()->read(1, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(metricSync()->results()[0])->toMatchArray(['status' => 'done', 'readThrough' => '2026-03-09'])
        ->and(figures())->toBe(['2026-03-08' => 5, '2026-03-09' => 2])
        ->and(DailyMetricRecord::query()->count())->toBe(3)
        // Only a stored figure is dropped, not every day that reads as zero
        ->and($writes->zeros)->toBe(1);
});

test('a short read that lacks a day leaves the listing incomplete and finished with', function (): void {
    $this->google->absentDays = ['2026-03-09'];
    metricSync()->plan();
    MetricSyncRecord::query()->update(['read_through' => '2026-03-08']);

    expect(metricSync()->read(1, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(metricSync()->results()[0]['status'])->toBe('incomplete')
        ->and(metricSync()->results()[0]['reason'])->toStartWith('Google left out days of ');

    // Planning again drops the old note
    metricSync()->plan();

    expect(metricSync()->results()[0])->toMatchArray(['status' => 'pending', 'reason' => '']);
});

test('a refused listing is failed by a single read', function (): void {
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    metricSync()->plan();

    expect(metricSync()->read(1, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(metricSync()->results()[0])->toMatchArray(['status' => 'failed', 'reason' => 'Google API GET failed (403): No access']);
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

test('a refused listing is recorded with the reason, and the next one is read', function (): void {
    $this->google->listings = ['locations/1', 'locations/2'];
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'No access']], 403);
    $log = Log::spy();

    expect(syncMetrics())->toContain('The metrics run is queued.')
        ->and(array_column(metricSync()->results(), 'status'))->toBe(['failed', 'done'])
        ->and(metricSync()->results()[0]['reason'])->toBe('Google API GET failed (403): No access')
        ->and(syncMetrics(['--report' => true]))->toContain('Listing', 'Status', 'Read through', 'Note', 'locations/1', 'failed', 'No access');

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

test('a listing Google keeps refusing is read after the others and given up after five refusals', function (): void {
    $this->google->listings = ['locations/1', 'locations/2'];
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'Backend error']], 500);
    metricSync()->plan();
    $read = static fn (): bool => metricSync()->read(1, now()->toDateTimeImmutable());

    expect($read)->toThrow(RateLimitedException::class)
        ->and($read())->toBeTrue()
        ->and(array_column(metricSync()->results(), 'status'))->toBe(['pending', 'done']);

    for ($refusals = 1; $refusals < 4; $refusals++) {
        expect($read)->toThrow(RateLimitedException::class);
    }

    expect($read())->toBeFalse()
        ->and(metricSync()->results()[0])->toMatchArray(['status' => 'failed', 'reason' => 'Google API GET failed (500): Backend error']);

    // The next run asks once, and does not wait on it again
    metricSync()->plan();

    expect(metricSync()->read(5, now()->toDateTimeImmutable()))->toBeFalse()
        ->and(array_column(metricSync()->results(), 'status'))->toBe(['failed', 'done']);
});

test('a read that succeeds starts the count of refusals again', function (): void {
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'Backend error']], 503);
    metricSync()->plan();

    expect(fn (): bool => metricSync()->read(1, now()->toDateTimeImmutable()))->toThrow(RateLimitedException::class)
        ->and(MetricSyncRecord::query()->value('attempts'))->toEqual(1);

    unset($this->google->answers['locations/1']);
    metricSync()->read(1, now()->toDateTimeImmutable());

    expect(MetricSyncRecord::query()->value('attempts'))->toEqual(0);
});

test('a used-up daily quota is not counted against the listing', function (): void {
    $this->google->answers['locations/1'] = FakeTransport::json(['error' => ['message' => 'Quota exceeded for requests per day']], 429);
    metricSync()->plan();

    for ($refusals = 0; $refusals < 6; $refusals++) {
        expect(fn (): bool => metricSync()->read(1, now()->toDateTimeImmutable()))->toThrow(RateLimitedException::class);
    }

    expect(metricSync()->results()[0]['status'])->toBe('pending')
        ->and(MetricSyncRecord::query()->value('attempts'))->toEqual(0);
});

test('a backfill asked for while a listing is being read stays to be read', function (): void {
    syncMetrics();
    metricSync()->plan();

    // Another process asks for a backfill while this listing's reply is on its way
    $this->google->meanwhile = static function (): void {
        MetricSyncRecord::query()->update(['read_through' => null, 'status' => MetricSync::PENDING]);
    };

    expect(metricSync()->read(1, now()->toDateTimeImmutable()))->toBeTrue()
        ->and(metricSync()->results()[0])->toMatchArray(['status' => 'pending', 'readThrough' => '']);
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

test('the command names what the site has not bound', function (string $contract): void {
    app()->offsetUnset($contract);

    expect(syncMetrics(exit: 1))->toContain('The site has not bound '.$contract.', so no metrics can be read.');
})->with([Transport::class, ReviewListingLookup::class]);

test('the run is scheduled daily on a site that supplies what it needs', function (): void {
    $event = collect(app(Schedule::class)->events())->first(static fn ($event): bool => str_contains((string) $event->command, 'listings-management:sync-metrics'));

    if (! $event instanceof Event) {
        throw new RuntimeException('The metrics run is not scheduled.');
    }

    expect($event->expression)->toBe('0 6 * * *');

    app()->instance(Credentials::class, new Credentials('id', 'secret', ''));

    expect($event->filtersPass(app()))->toBeFalse();

    app()->instance(Credentials::class, new Credentials('id', 'secret', 'refresh'));

    expect($event->filtersPass(app()))->toBeTrue();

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

test('a queue that runs the job at once reads every listing', function (): void {
    $this->google->listings = array_map(static fn (int $number): string => 'locations/'.$number, [1, 2, 3, 4, 5, 6]);
    syncMetrics();

    expect(array_column(metricSync()->results(), 'status'))->toBe(array_fill(0, 6, 'done'));
});

test('a job outlasts the read retries and gives up after repeated failures', function (): void {
    // Runs a line of the job, so a mutation of its settings is tried against this test
    expect((new SyncMetrics)->middleware())->toHaveCount(1);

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
