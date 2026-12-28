<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Statamic\Facades\Collection;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\Console\SyncListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The listing sync run by hand.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/SyncListingsCommandTest.php
 */
covers(SyncListings::class, ListingSyncRunner::class, ListingSyncEntries::class, ServiceProvider::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'east', ListingContent::address());
    ListingContent::entry('clinical_locations', 'west');
});

/**
 * @param  array<mixed>  $arguments  The command's arguments and options.
 * @return array{int, string} The exit status and the output.
 */
function syncByHand(array $arguments): array
{
    $status = Artisan::call('statamic:listings-management:sync', $arguments);

    return [$status, str_replace("\r\n", "\n", Artisan::output())];
}

function handKey(string $account, string $storeCode): string
{
    return 'gbp-listings:settled:'.hash('sha256', $account.'/'.$storeCode);
}

/** A provider at both locations, one listing to update and one to create. */
function janeAtBoth(): FakeTransport
{
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west']] + ListingContent::personName());

    return ListingContent::listings(['accounts/101' => [], 'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old']]]);
}

it('asks for entry ids or all of them, one of the two', function (array $arguments): void {
    expect(syncByHand($arguments))->toBe([1, "Give entry ids or --all, one of the two.\n"]);
})->with([
    'neither' => [[]],
    'both' => [['entries' => ['clinical_locations-west'], '--all' => true]],
]);

it('refuses a silo it does not have', function (): void {
    [$status, $output] = syncByHand(['--all' => true, '--silo' => 'nope']);

    expect($status)->toBe(1)->and($output)->toStartWith('Unknown silo: nope. Known silos: uams');
});

it('does not read an empty silo as every silo', function (): void {
    $google = janeAtBoth();

    [$status, $output] = syncByHand(['--all' => true, '--silo' => '']);

    expect($status)->toBe(1)->and($output)->toStartWith('Unknown silo: .')
        ->and($google->requests)->toBe([]);
});

it('passes over a listing Google does not show yet', function (): void {
    ListingContent::listings(['accounts/101' => []]);
    Cache::forever(handKey('accounts/101', 'west'), ['listing' => 'locations/1', 'awaiting_inventory' => true]);

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west']]);

    expect($status)->toBe(0)
        ->and($output)->toContain('west  uams  live  skip  New listing is not yet visible in Google inventory', 'Done: 1 skip');
});

it('says which ids are no published provider or location, and syncs the rest', function (): void {
    ListingContent::entry('organizations', 'partner');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);

    [$status, $output] = syncByHand(['entries' => ['organizations-partner', 'gone', 'clinical_locations-west']]);

    expect($status)->toBe(1)
        ->and($output)->toContain('organizations-partner is not a published provider or location', 'gone is not a published provider or location', 'west  uams  live  update', 'Done: 1 update');
});

it('fails where there is nothing to sync', function (): void {
    expect(syncByHand(['entries' => ['gone']]))->toBe([1, "gone is not a published provider or location\nNothing to sync\n"]);
});

it('writes nothing in a dry run, and keeps nothing', function (): void {
    $google = janeAtBoth();
    Cache::forever(handKey('accounts/102', 'jane_west'), ['fingerprint' => 'before', 'listing' => 'locations/2']);

    [$status, $output] = syncByHand(['entries' => ['people-jane'], '--dry-run' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('jane_east  uams  dry-run  create', 'jane_west  uams  dry-run  update', 'Done: 1 create, 1 update')
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toBe([])
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toBe([])
        ->and(Cache::get(handKey('accounts/102', 'jane_west')))->toBe(['fingerprint' => 'before', 'listing' => 'locations/2'])
        ->and(Cache::has(handKey('accounts/102', 'jane_east')))->toBeFalse();
});

it('writes live, runs a listing once however often it is asked for, and keeps the fingerprint as it was', function (): void {
    $google = janeAtBoth();
    Cache::forever(handKey('accounts/102', 'jane_west'), ['fingerprint' => 'before', 'listing' => 'locations/2']);

    // A location asks for its providers' listings too
    [$status, $output] = syncByHand(['--all' => true, '--silo' => 'uams']);

    expect($status)->toBe(0)
        ->and(substr_count($output, 'jane_west  '))->toBe(1)
        ->and(substr_count($output, 'jane_east  '))->toBe(1)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1)
        // The fingerprint stays in the cache and the listing's name in the records that outlive a cache clear
        ->and(Cache::get(handKey('accounts/102', 'jane_west')))->toBe(['fingerprint' => 'before'])
        ->and(app(ListingRecords::class)->listing(handKey('accounts/102', 'jane_west')))->toBe(['listing' => 'locations/2'])
        // The new listing's name is kept, so nothing creates it twice
        ->and(Cache::has(handKey('accounts/102', 'jane_east')))->toBeFalse()
        ->and(app(ListingRecords::class)->listing(handKey('accounts/102', 'jane_east')))->toBe(['listing' => 'locations/100']);
});

it("covers a parent location's child locations and their providers, each listing once", function (array $ids): void {
    ListingContent::entry('clinical_locations', 'campus', ListingContent::address());
    ListingContent::entry('clinical_locations', 'child');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-child']] + ListingContent::personName());
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    $tree = $structure instanceof CollectionStructure ? $structure->makeTree('default', [['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child']]]]) : null;
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The locations are not structured.');
    }

    $tree->save();
    ListingContent::listings(['accounts/101' => [], 'accounts/102' => []]);

    [$status, $output] = syncByHand(['entries' => $ids, '--silo' => 'uams']);

    expect($status)->toBe(0)
        ->and(substr_count($output, 'campus  '))->toBe(1)
        ->and(substr_count($output, 'campus_child  '))->toBe(1)
        ->and(substr_count($output, 'jane_child  '))->toBe(1);
})->with([
    'the parent alone' => [['clinical_locations-campus']],
    'the parent and a child it covers' => [['clinical_locations-campus', 'clinical_locations-child']],
]);

it('runs a listing a queued run has settled', function (): void {
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);
    app(ListingSyncRunner::class)->run('clinical_locations-west');
    $kept = Cache::get(handKey('accounts/101', 'west'));

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west']]);

    expect($kept)->toHaveKey('fingerprint')
        ->and($status)->toBe(0)
        ->and($output)->toContain('west  uams  live  ', 'Done: 1 ')
        ->and(Cache::get(handKey('accounts/101', 'west')))->toBe($kept);
});

it('syncs only the listings of the silo asked for', function (): void {
    config()->set('aether-listings-management.silos.partner', ['accounts' => ['location' => 'accounts/201', 'provider' => 'accounts/202']]);
    config()->set('aether-listings-management.modes.partner', 'live');

    $google = janeAtBoth();

    expect(syncByHand(['--all' => true, '--silo' => 'partner']))->toBe([0, "Done: no listings\n"])
        ->and($google->requests)->toBe([]);
});

it('does not run while the lock is held', function (): void {
    $google = janeAtBoth();
    Cache::lock(ListingSyncRunner::LOCK, 60)->get();

    expect(syncByHand(['--all' => true]))->toBe([1, "A sync is already running. Try again when it finishes.\n"])
        ->and($google->requests)->toBe([]);
});

it('lets the lock go when it ends', function (): void {
    janeAtBoth();

    syncByHand(['--all' => true]);

    expect(Cache::lock(ListingSyncRunner::LOCK, 60)->get())->toBeTrue()
        ->and(SyncListings::LOCK_SECONDS)->toBe(3600);
});

it('exits non-zero for a listing a person has to look at', function (): void {
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west'], ['name' => 'locations/3', 'storeCode' => 'west']]]);

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west']]);

    expect($status)->toBe(1)->and($output)->toContain('west  uams  live  review  Store code is on 2 listings', 'Done: 1 review');
});

it('exits non-zero for a listing held back for review', function (): void {
    ListingContent::listings(['accounts/101' => []]);
    Cache::forever(handKey('accounts/101', 'west'), ['listing' => 'locations/1']);

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west']]);

    expect($status)->toBe(1)->and($output)->toContain('west  uams  live  review  Listing sync needs review before writing', 'Done: 1 review');
});

it('exits non-zero for an error', function (): void {
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]], 400);

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west']]);

    expect($status)->toBe(1)->and($output)->toContain('west  uams  live  error', 'Done: 1 error');
});

it('stops at a rate limit', function (): void {
    ListingContent::entry('clinical_locations', 'north');
    $google = ListingContent::listings(['accounts/101' => [
        ['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old'],
        ['name' => 'locations/3', 'storeCode' => 'north', 'title' => 'Old'],
    ]], 429);

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west', 'clinical_locations-north']]);

    expect($status)->toBe(1)
        ->and($output)->toContain('Stopped: Google is rate limiting this account. Run again later.', 'Done: 1 error')
        ->and(ListingContent::sent($google, 'PATCH', '/locations/1'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/3'))->toBe([]);
});

it('stops at the daily pause and prints when creates resume', function (): void {
    $google = janeAtBoth();
    // 2030-01-02 08:00:00 UTC, midnight Pacific
    app(CreateQuotaStore::class)->pauseUntil(1_893_571_200);

    [$status, $output] = syncByHand(['entries' => ['people-jane']]);

    expect($status)->toBe(1)
        ->and($output)->toContain('Stopped: creates are paused until '.CreateQuota::format(1_893_571_200).'. Run again after that.', 'Done: 1 deferred')
        ->and($output)->not->toContain('jane_west  ')
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toBe([]);
});

it('stops where Google cannot be read', function (): void {
    config()->set('aether-listings-management.credentials', []);
    janeAtBoth();

    [$status, $output] = syncByHand(['entries' => ['people-jane']]);

    expect($status)->toBe(1)->and($output)->toMatch('/^Stopped: .{10,}/')
        ->and(Cache::lock(ListingSyncRunner::LOCK, 60)->get())->toBeTrue();
});

it('counts each action, listed by name', function (): void {
    ListingContent::listings(['accounts/101' => [
        ['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old'],
        ['name' => 'locations/3', 'storeCode' => 'north', 'title' => 'Old'],
    ]]);
    ListingContent::entry('clinical_locations', 'north');

    [$status, $output] = syncByHand(['entries' => ['clinical_locations-west', 'clinical_locations-north', 'clinical_locations-east'], '--dry-run' => true]);

    expect($status)->toBe(0)->and($output)->toEndWith("Done: 1 create, 2 update\n");
});

it('keeps only the fingerprint and the name for a listing now visible', function (): void {
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);
    Cache::forever(handKey('accounts/101', 'west'), ['listing' => 'locations/1', 'awaiting_inventory' => true, 'fingerprint' => 'before']);

    syncByHand(['entries' => ['clinical_locations-west']]);

    expect(Cache::get(handKey('accounts/101', 'west')))->toBe(['fingerprint' => 'before'])
        ->and(app(ListingRecords::class)->listing(handKey('accounts/101', 'west')))->toBe(['listing' => 'locations/1']);
});

it('names the reason before and in a dry run it did not ask for', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    $google = janeAtBoth();

    [$status, $output] = syncByHand(['entries' => ['people-jane']]);

    expect($status)->toBe(0)
        ->and($output)->toStartWith("A live silo runs as a dry run here: the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST.\n")
        ->toContain('jane_east  uams  dry-run  create  Dry run, no listing created (the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST)')
        ->toContain('jane_west  uams  dry-run  update  Dry run, no write made (the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST)')
        ->and($google->writes())->toBe([]);

    // Asked for, a dry run needs no reason
    expect(syncByHand(['entries' => ['people-jane'], '--dry-run' => true])[1])->not->toContain('APP_URL');
});

it('says nothing about production where no silo is live, or on production', function (): void {
    janeAtBoth();
    expect(syncByHand(['entries' => ['people-jane']])[1])->not->toContain('runs as a dry run here');

    config()->set(['aether-listings-management.production_host' => '', 'aether-listings-management.modes' => ['uams' => 'dry-run']]);
    expect(syncByHand(['entries' => ['people-jane']])[1])->not->toContain('runs as a dry run here');
});

it('writes nothing from a copy that kept the production settings, and says what the live site has to set', function (): void {
    config()->set('aether-listings-management.production_marker', '');
    $google = janeAtBoth();

    [$status, $output] = syncByHand(['entries' => ['people-jane']]);

    expect($status)->toBe(0)
        ->and($output)->toStartWith('A live silo runs as a dry run here: BUSINESS_PROFILE_PRODUCTION_MARKER is not set. If this is the live site, put the line ')
        ->toContain('Dry run, no write made (BUSINESS_PROFILE_PRODUCTION_MARKER is not set)', 'Dry run, no listing created (BUSINESS_PROFILE_PRODUCTION_MARKER is not set)')
        ->and($google->writes())->toBe([]);
});
