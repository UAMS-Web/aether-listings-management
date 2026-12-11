<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * One saved entry run through the listing sync.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingSyncRunnerTest.php
 */
covers(ListingSyncRunner::class, ListingSyncEntries::class);

beforeEach(function (): void {
    ListingContent::site();
});

function runListings(string $id): ?int
{
    return app(ListingSyncRunner::class)->run($id);
}

it('uses the review match for the same provider listing and skips unchanged settled inputs', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $person = ListingContent::entry('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
    ] + ListingContent::personName());
    $google = ListingContent::listings([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/102/locations/2'))
        ->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-jane']);

    runListings('people-jane');
    $patches = ListingContent::sent($google, 'PATCH', '/locations/2');
    expect($patches)->toHaveCount(1)
        ->and(data_get(json_decode((string) $patches[0]['body'], true), 'websiteUri'))->toStartWith('https://uamshealth.com/provider/jane/');

    $count = count($google->requests);
    runListings('people-jane');
    expect($google->requests)->toHaveCount($count);

    $person->set('bio_clinical_short', 'Updated provider bio.');
    $person->saveQuietly();
    runListings('people-jane');

    expect(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(2);
});

it('lets updates through while a create is paused and says when to come back', function (): void {
    $log = Log::spy();
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('clinical_locations', 'east', ListingContent::address());
    $person = ListingContent::entry('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west'],
    ] + ListingContent::personName());
    $google = ListingContent::listings([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    $items = app(ListingSyncEntries::class)->items($person);
    expect(array_column($items, 'storeCode'))->toBe(['jane_east', 'jane_west'])
        ->and($items[0]->fields)->toHaveKeys(['title', 'storefrontAddress', 'categories']);

    $until = time() + 120;
    app(CreateQuotaStore::class)->pauseUntil($until);

    expect(runListings('people-jane'))->toBe($until)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toBe([]);

    app(CreateQuotaStore::class)->pauseUntil(time() - 1);

    expect(runListings('people-jane'))->toBeNull()
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1);
    $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context): bool => $message === 'Listing sync outcome.'
        && $context['entry'] === 'people-jane' && isset($context['action']))->atLeast()->once();
});

it('waits for another run to finish', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $google = ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']]]);
    $lock = Cache::lock(ListingSyncRunner::LOCK, 60);
    expect($lock->get())->toBeTrue();
    $before = time();

    expect(runListings('clinical_locations-west'))->toBeGreaterThanOrEqual($before + 15)->toBeLessThanOrEqual(time() + 15)
        ->and($google->requests)->toBe([]);

    $lock->release();
    runListings('clinical_locations-west');

    expect($google->requests)->not->toBe([])
        // Its own lock is given back
        ->and(Cache::lock(ListingSyncRunner::LOCK, 60)->get())->toBeTrue();
});

it('repeats a dry run off the production host and writes nothing', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    $clinic = ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $google = ListingContent::listings([
        'accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']],
    ]);

    expect(array_column(app(ListingSyncEntries::class)->items($clinic), 'storeCode'))->toBe(['west', 'jane_west']);

    runListings('clinical_locations-west');
    $count = count($google->requests);
    runListings('clinical_locations-west');

    expect(count($google->requests))->toBeGreaterThan($count)
        ->and($google->writes())->toHaveCount(0);
});

it('makes no Google request for an excluded clinic, a barred provider or a silo that is off', function (): void {
    ListingContent::entry('clinical_locations', 'west', [
        'google_business_profile_exclude_query' => true,
        'google_business_profile_exclude_providers_query' => true,
    ]);
    ListingContent::entry('clinical_locations', 'east');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']] + ListingContent::personName());
    ListingContent::entry('people', 'john', ['clinical_locations' => ['clinical_locations-east']]);
    $google = ListingContent::listings([]);

    expect(runListings('clinical_locations-west'))->toBeNull()
        ->and(runListings('people-jane'))->toBeNull()
        ->and(runListings('people-john'))->toBeNull()
        ->and(runListings('no-such-entry'))->toBeNull();

    config()->set('aether-listings-management.modes', ['uams' => 'off']);

    expect(runListings('clinical_locations-east'))->toBeNull()
        ->and($google->requests)->toBe([]);
});

it('retries a rate-limited update without settling its inputs', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $google = ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']]], 429);

    expect(static fn (): ?int => runListings('clinical_locations-west'))
        ->toThrow(RateLimitedException::class, 'Google listing sync will retry after a temporary failure.');

    runListings('clinical_locations-west');

    expect(ListingContent::sent($google, 'PATCH', '/locations/1'))->toHaveCount(2);
});

it('does not create again while a partially configured listing is missing from the inventory', function (): void {
    $log = Log::spy();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address() + ['google_business_profile_has_wheelchair_accessible_entrance' => true]);
    $inventory = new class
    {
        public ?string $visible = null;

        /** @var array<array-key, mixed> */
        public array $created = [];
    };
    $google = ListingContent::google(static function (string $method, string $path, array $query, array $data) use ($inventory): ?HttpResponse {
        if ($path === '/v1/accounts') {
            return ListingContent::accounts('accounts/101');
        }

        if ($path === '/v1/attributes') {
            return FakeTransport::json(['attributeMetadata' => [['valueType' => 'BOOL', 'parent' => 'attributes/has_wheelchair_accessible_entrance']]]);
        }

        if ($path === '/v1/accounts/101/locations') {
            if ($method === 'POST') {
                $inventory->created = $data + ['name' => 'locations/9'];

                return FakeTransport::json(['name' => 'locations/9']);
            }

            return FakeTransport::json(['locations' => $inventory->visible === null ? [] : [['name' => $inventory->visible] + $inventory->created]]);
        }

        if ($path === '/v1/locations/9/attributes') {
            if ($method === 'GET') {
                return FakeTransport::json(['attributes' => []]);
            }

            return $inventory->visible === null ? FakeTransport::json(['error' => ['message' => 'Per-minute limit']], 429) : FakeTransport::json([]);
        }

        return null;
    });

    $run = static fn (): ?int => runListings('clinical_locations-west');

    expect($run)->toThrow(RateLimitedException::class);
    expect($run)->toThrow(RateLimitedException::class);
    expect(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount(1);
    $log->shouldHaveReceived('info')->with('New listing is not yet visible in Google inventory.', ['entry' => 'clinical_locations-west', 'store_code' => 'west'])->once();

    // Another listing with the code is not the one created
    $inventory->visible = 'locations/99';
    expect($run())->toBeNull()
        ->and(ListingContent::sent($google, 'PATCH', '/locations/9/attributes'))->toHaveCount(1);
    $log->shouldHaveReceived('warning')->with('Listing sync needs review before writing.', ['entry' => 'clinical_locations-west', 'store_code' => 'west'])->once();

    $inventory->visible = 'locations/9';
    expect($run())->toBeNull()
        ->and(ListingContent::sent($google, 'PATCH', '/locations/9/attributes'))->toHaveCount(2)
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount(1);

    $count = count($google->requests);
    expect($run())->toBeNull()
        ->and($google->requests)->toHaveCount($count);
});

it('repairs a partial update after an editor restores the previously settled title', function (): void {
    $entry = ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    $remote = app(ListingSyncEntries::class)->items($entry)[0]->fields + ['name' => 'locations/9', 'storeCode' => 'west'];
    $previous = $remote['title'];
    $google = ListingContent::google(static function (string $method, string $path, array $query, array $data) use (&$remote): ?HttpResponse {
        if ($path === '/v1/accounts') {
            return ListingContent::accounts('accounts/101');
        }

        if ($path === '/v1/attributes') {
            return FakeTransport::json(['attributeMetadata' => [['valueType' => 'BOOL', 'parent' => 'attributes/has_wheelchair_accessible_entrance']]]);
        }

        return match ([$path, $method]) {
            ['/v1/accounts/101/locations', 'GET'] => FakeTransport::json(['locations' => [$remote]]),
            ['/v1/locations/9/attributes', 'GET'] => FakeTransport::json(['attributes' => []]),
            ['/v1/locations/9', 'PATCH'] => FakeTransport::json($remote = array_replace($remote, $data)),
            ['/v1/locations/9/attributes', 'PATCH'] => FakeTransport::json(['error' => ['message' => 'Per-minute limit']], 429),
            default => null,
        };
    });

    $run = static fn (): ?int => runListings('clinical_locations-west');
    expect($run())->toBeNull();
    $count = count($google->requests);
    expect($run())->toBeNull()
        ->and($google->requests)->toHaveCount($count);

    $entry->set('title', 'Changed clinic title');
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', true);
    $entry->saveQuietly();

    expect($run)->toThrow(RateLimitedException::class);
    expect($remote['title'])->toBe('Changed clinic title');

    $entry->set('title', $previous);
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', null);
    $entry->saveQuietly();

    expect($run())->toBeNull()
        ->and($remote['title'])->toBe($previous)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/9'))->toHaveCount(2);
});

it('blocks a live provider write when the public site has another address', function (): void {
    $log = Log::spy();
    config()->set('aether-listings-management.content.production_root', 'https://elsewhere.example.test/');
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']] + ListingContent::personName());
    $google = ListingContent::listings([]);

    expect(runListings('people-jane'))->toBeNull()
        ->and($google->requests)->toBe([]);
    $log->shouldHaveReceived('warning')->with('Provider listing sync needs the public site at its production address.', ['entry' => 'people-jane'])->once();
});

it('remembers the photos sent to a listing', function (): void {
    config()->set('aether-listings-management.mapping.logo', 'https://uamshealth.com/logo.png');
    $entry = ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    $google = ListingContent::google(static function (string $method, string $path): HttpResponse {
        if ($path === '/v1/accounts') {
            return ListingContent::accounts('accounts/101');
        }

        return match (true) {
            str_ends_with($path, '/media') && $method === 'GET' => FakeTransport::json(['mediaItems' => []]),
            str_ends_with($path, '/media') => FakeTransport::json(['name' => 'media/1']),
            $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]),
            default => FakeTransport::json(['name' => 'locations/1', 'attributes' => []]),
        };
    });

    runListings('clinical_locations-west');
    $sent = array_values(array_filter($google->writes(), static fn (array $request): bool => str_ends_with($request['url'], '/media')));
    expect($sent)->toHaveCount(1)
        ->and(Cache::get('gbp-listings:photos:'.hash('sha256', 'locations/1')))->toBe(['https://uamshealth.com/logo.png']);

    $entry->set('title', 'Changed');
    $entry->saveQuietly();
    runListings('clinical_locations-west');

    expect(array_filter($google->writes(), static fn (array $request): bool => str_ends_with($request['url'], '/media')))->toHaveCount(1);
});
