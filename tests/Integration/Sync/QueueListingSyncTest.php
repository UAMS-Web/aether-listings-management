<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\DispatchListingSync;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncQueue;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * Entry events queue the listing sync, and the queued job keeps its retry rules.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/QueueListingSyncTest.php
 */
covers(DispatchListingSync::class, SyncListingEntry::class, ServiceProvider::class, ListingSyncQueue::class, ListingSyncEntries::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::collections('pages');
    config()->set('queue.default', 'database');
    // Statamic queues work of its own on a save
    Schema::create('jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Bus::fake([SyncListingEntry::class]);
});

/** Make an entry and save it as the Control Panel would, with its events. */
function save(string $collection, string $slug, bool $published = true): Entry
{
    $entry = ListingContent::entry($collection, $slug, published: $published);
    $entry->save();

    return $entry;
}

/** @return list<SyncListingEntry> */
function queued(): array
{
    $jobs = [];

    foreach (Bus::dispatched(SyncListingEntry::class) as $job) {
        if ($job instanceof SyncListingEntry) {
            $jobs[] = $job;
        }
    }

    return $jobs;
}

/** Run the job for an entry, and give back the queue's side of it. */
function runJob(string $entryId): FakeJob
{
    $job = new SyncListingEntry($entryId);
    $job->withFakeQueueInteractions();
    $job->handle(app(ListingSyncRunner::class));

    $queued = $job->job;

    if (! $queued instanceof FakeJob) {
        throw new RuntimeException('The job has no queue side.');
    }

    return $queued;
}

it('queues one delayed job for a saved location or provider', function (string $collection): void {
    save($collection, 'west');

    expect(queued())->toHaveCount(1)
        ->and([queued()[0]->entryId, queued()[0]->delay, queued()[0]->afterCommit, queued()[0]->connection, queued()[0]->queue, queued()[0]->recheck])
        ->toBe([$collection.'-west', 20, true, null, null, false]);
})->with(['clinical_locations', 'people']);

it('queues nothing for any other entry, or one that is not published', function (): void {
    save('pages', 'about');
    save('organizations', 'partner');
    save('clinical_locations', 'draft', published: false);

    expect(queued())->toBe([]);
});

it('follows the configured collections', function (): void {
    config()->set('aether-listings-management.content', ['locations' => 'pages', 'providers' => 'organizations']);

    save('clinical_locations', 'west');
    save('people', 'jane');
    save('pages', 'about');
    save('organizations', 'partner');

    expect(array_column(queued(), 'entryId'))->toBe(['pages-about', 'organizations-partner']);
});

it('queues one job for two saves and a scheduled publication', function (): void {
    $entry = save('clinical_locations', 'west');
    $entry->save();
    EntryScheduleReached::dispatch($entry);

    expect(queued())->toHaveCount(1);
});

it('queues a job for a scheduled publication on its own', function (): void {
    EntryScheduleReached::dispatch(ListingContent::entry('clinical_locations', 'west'));

    expect(array_column(queued(), 'entryId'))->toBe(['clinical_locations-west']);
});

it('queues only where a silo is switched on', function (array $modes, int $jobs): void {
    config()->set('aether-listings-management.modes', $modes);

    save('clinical_locations', 'west');

    expect(queued())->toHaveCount($jobs);
})->with([
    'none' => [[], 0],
    'every one off' => [['uams' => 'off', 'partner' => 'off'], 0],
    'the second one a dry run' => [['partner' => 'dry-run'], 1],
]);

it('reads the mode of a silo with a numeric name', function (): void {
    config()->set('aether-listings-management.silos', ['2' => []]);
    config()->set('aether-listings-management.modes', ['2' => 'live']);

    save('clinical_locations', 'west');

    expect(queued())->toHaveCount(1);
});

it('uses the configured queue connection and name', function (): void {
    config()->set('queue.connections.listings', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
    config()->set('queue.default', 'sync');
    config()->set('aether-listings-management.sync.queue', ['connection' => 'listings', 'name' => 'google']);

    save('clinical_locations', 'west');

    expect([queued()[0]->connection, queued()[0]->queue])->toBe(['listings', 'google']);
});

it('says so and queues nothing on a queue that keeps no jobs', function (string $driver): void {
    config()->set('queue.connections.none', ['driver' => $driver]);
    config()->set('queue.default', 'none');

    $log = Log::spy();

    save('clinical_locations', 'west');

    expect(queued())->toBe([]);
    $log->shouldHaveReceived('warning')->with('Listing sync needs a queue connection that stores jobs for a worker.')->once();
})->with(['sync', 'null']);

it('listens for both events where the sync is switched on', function (): void {
    foreach ([EntrySaved::class, EntryScheduleReached::class] as $event) {
        expect(Event::getRawListeners()[$event])->toContain(DispatchListingSync::class);
    }
});

it('lets updates through while a create is paused, and waits for the pause without counting a failure', function (): void {
    ListingContent::entry('clinical_locations', 'east', ListingContent::address());
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west']] + ListingContent::personName());
    $google = ListingContent::listings(['accounts/101' => [], 'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old']]]);
    app(CreateQuotaStore::class)->pauseUntil(time() + 120);

    $queued = runJob('people-jane');

    expect($queued->isReleased())->toBeTrue()
        ->and($queued->releaseDelay)->toBeGreaterThanOrEqual(118)->toBeLessThanOrEqual(120)
        ->and($queued->hasFailed())->toBeFalse()
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toBe([]);
});

it('leaves the queue where there is nothing left to do', function (): void {
    ListingContent::listings([]);

    expect(runJob('gone')->isReleased())->toBeFalse();
});

it('throws a rate limit, to be retried with growing waits', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]], 429);

    expect(static fn (): FakeJob => runJob('clinical_locations-west'))->toThrow(RateLimitedException::class);
});

it('is queued with the limits a run needs, for any worker', function (): void {
    // As the queue stores it, which is what a worker reads
    Queue::connection('database')->push(new SyncListingEntry('people-jane'));
    $payload = json_decode(Values::str(DB::table('jobs')->latest('id')->value('payload')), true, flags: JSON_THROW_ON_ERROR);
    $job = new SyncListingEntry('people-jane');

    expect(Arr::only(Values::arr($payload), ['maxTries', 'maxExceptions', 'timeout', 'backoff']))
        ->toEqual(['maxTries' => 0, 'maxExceptions' => 5, 'timeout' => 60, 'backoff' => '30,60,120,300,600'])
        ->and([$job->uniqueId(), $job->uniqueFor, DispatchListingSync::DELAY])->toBe(['people-jane', 1800, 20]);
});

it('says so, without failing the save, where the connection is not configured', function (): void {
    config()->set('aether-listings-management.sync.queue.connection', 'misnamed');
    $log = Log::spy();

    save('clinical_locations', 'west');

    expect(queued())->toBe([]);
    $log->shouldHaveReceived('warning')->with('Listing sync names a queue connection that is not configured.', ['connection' => 'misnamed'])->once();
});
