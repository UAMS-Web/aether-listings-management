<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Console\OrphanListingsCommand;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileOrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\StateFile;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The orphan check and closing run by hand, and the file the records are kept in.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/OrphanListingsCommandTest.php
 */
covers(OrphanListingsCommand::class, FileOrphanRecords::class, ServiceProvider::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']] + ListingContent::personName());
});

/**
 * @param  array<mixed>  $arguments  The command's options.
 * @return array{int, string} The exit status and the output.
 */
function orphansByHand(array $arguments = []): array
{
    $status = Artisan::call('statamic:listings-management:orphans', $arguments);

    return [$status, str_replace("\r\n", "\n", Artisan::output())];
}

/** An unpublished provider whose one listing Google shows, recorded `$daysAgo` days ago. */
function unpublishedJane(int $daysAgo): FakeTransport
{
    $jane = Entry::find('people-jane');
    if (! $jane instanceof EntryItem) {
        throw new RuntimeException('The provider is not saved.');
    }

    $jane->published(false);
    $jane->saveQuietly();
    Date::setTestNow('2026-12-11 12:00:00');
    app()->forgetInstance(Client::class);
    $listing = ['name' => 'locations/2', 'storeCode' => 'jane_west', 'openInfo' => ['status' => 'OPEN']];
    $google = ListingContent::google(static fn (string $method, string $path, array $query): ?HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101', 'accounts/102'),
        $path === '/v1/accounts/102/locations' => FakeTransport::json(['locations' => [$listing]]),
        $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => []]),
        $path === '/v1/locations/2/attributes' => FakeTransport::json($method === 'GET' ? ['attributes' => []] : []),
        $path === '/v1/locations/2' => FakeTransport::json($listing),
        default => null,
    });
    app(OrphanRecords::class)->record(['jane_west' => ['cause' => 'unpublished', 'since' => Date::now()->getTimestamp() - $daysAgo * 86400, 'closed' => null]]);

    return $google;
}

it('reports each orphan with the days left, and writes nothing for a report', function (): void {
    $google = unpublishedJane(10);

    [$status, $output] = orphansByHand(['--report' => true]);

    expect($status)->toBe(0)
        ->and($output)->toBe("jane_west  uams  unpublished  since 2026-12-01  4 days left\n1 orphaned listing\n")
        ->and($google->writes())->toBe([]);

    // Due, a report still closes nothing
    unpublishedJane(15);
    [$status, $output] = orphansByHand(['--report' => true]);

    expect($status)->toBe(0)
        ->and($output)->toBe("jane_west  uams  unpublished  since 2026-11-26  0 days left\n1 orphaned listing\n")
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBeNull();
});

it('says so when nothing is orphaned', function (): void {
    ListingContent::listings(['accounts/101' => [], 'accounts/102' => []]);

    expect(orphansByHand())->toBe([0, "No orphaned listings.\n"]);
});

it('closes what is due after 14 days, and prints each step', function (): void {
    $google = unpublishedJane(15);

    [$status, $output] = orphansByHand();

    expect($status)->toBe(0)
        ->and($output)->toContain("jane_west  live  close  Closed after 14 days: unpublished\n")
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/2'))->toHaveCount(1);
});

it('runs every silo as a dry run on request', function (): void {
    $google = unpublishedJane(15);

    [$status, $output] = orphansByHand(['--dry-run' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain("jane_west  dry-run  close  Dry run, no write made: unpublished for 14 days\n")
        ->and($google->writes())->toBe([]);
});

it('does not run while a sync holds the lock', function (): void {
    unpublishedJane(15);
    $lock = Cache::lock(ListingSyncRunner::LOCK, 60);
    $lock->get();

    expect(orphansByHand())->toBe([1, "A sync is already running. Try again when it finishes.\n"]);

    $lock->release();
});

it('stops when Google refuses the request, and releases the lock', function (): void {
    unpublishedJane(15);
    ListingContent::google(static fn (): HttpResponse => FakeTransport::json(['error' => ['message' => 'Denied']], 403));

    [$status, $output] = orphansByHand();

    expect($status)->toBe(1)
        ->and($output)->toStartWith('Stopped: ')->toContain('Denied')
        ->and(Cache::lock(ListingSyncRunner::LOCK, 1)->get())->toBeTrue();
});

it('checks nothing when the records cannot be read', function (): void {
    $directory = Values::str(config('aether-listings-management.state_path'));
    mkdir($directory, 0777, true);
    file_put_contents($directory.'/orphans.json', '{broken');

    expect(orphansByHand())->toBe([1, "The orphan records could not be read, so nothing was checked.\n"]);
});

it('keeps listings and orphans apart, merges rows, and forgets one code from both', function (): void {
    $records = new FileOrphanRecords(new StateFile(Values::str(config('aether-listings-management.state_path')).'/records-test.json'));
    $row = static fn (string $slug): array => ['kind' => 'location', 'silo' => 'uams', 'location' => 'x', 'provider' => null, 'slugs' => [$slug, '', '']];

    expect($records->readable())->toBeTrue()
        ->and($records->listings())->toBe([])
        ->and($records->orphans())->toBe([]);

    $records->remember(['a' => $row('a')]);
    $records->remember(['b' => $row('b')]);
    $records->record(['a' => ['cause' => 'deleted', 'since' => 5, 'closed' => null], 'b' => ['cause' => 'unpublished', 'since' => 6, 'closed' => null]]);
    $records->remember(['c' => $row('c')]);

    expect(array_keys($records->listings()))->toBe(['a', 'b', 'c'])
        ->and(array_keys($records->orphans()))->toBe(['a', 'b']);

    $records->forget('a');

    expect(array_keys($records->listings()))->toBe(['b', 'c'])
        ->and($records->orphans())->toBe(['b' => ['cause' => 'unpublished', 'since' => 6, 'closed' => null]]);
});

it('prints a closed listing with its date, and each date', function (): void {
    unpublishedJane(20);
    app(OrphanRecords::class)->record(['jane_west' => ['cause' => 'unpublished', 'since' => Date::now()->getTimestamp() - 20 * 86400, 'closed' => Date::now()->getTimestamp() - 5 * 86400]]);

    expect(orphansByHand(['--report' => true]))->toBe([0, "jane_west  uams  unpublished  since 2026-11-21  closed 2026-12-06\n1 orphaned listing\n"]);
});

it('schedules the closing daily at five, without overlap, once the credentials are complete', function (): void {
    config()->set('aether-listings-management.sync.enabled', true);
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('The add-on is not registered.');
    }

    $provider->bootAddon();
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn (Event $event): bool => str_contains((string) $event->command, 'listings-management:orphans')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 5 * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->filtersPass(app()))->toBeTrue();

    config()->set('aether-listings-management.credentials', ['client_id' => '', 'client_secret' => '', 'refresh_token' => '']);

    expect($events[0]->filtersPass(app()))->toBeFalse();
});

it('names the reason before and in a dry run it did not ask for', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    $google = unpublishedJane(15);

    [$status, $output] = orphansByHand();

    expect($status)->toBe(0)
        ->and($output)->toContain("A live silo runs as a dry run here: the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST.\n")
        ->toContain("jane_west  dry-run  close  Dry run, no write made (the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST): unpublished for 14 days\n")
        ->and($google->writes())->toBe([])
        // Asked for, a dry run needs no reason, and a report closes nothing anywhere
        ->and(orphansByHand(['--dry-run' => true])[1])->not->toContain('APP_URL')
        ->and(orphansByHand(['--report' => true])[1])->not->toContain('APP_URL');
});
