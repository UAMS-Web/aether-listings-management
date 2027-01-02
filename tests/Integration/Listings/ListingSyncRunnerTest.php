<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\FileListingRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\TemporaryPaths;

/**
 * One saved entry run through the listing sync.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingSyncRunnerTest.php
 */
covers(ListingSyncRunner::class, ListingSyncEntries::class, FileListingRecords::class);

beforeEach(function (): void {
    ListingContent::site();
});

/**
 * @return array{listing?: string, awaiting_inventory?: bool}
 */
function keptListing(string $key): array
{
    return app(ListingRecords::class)->listing($key);
}

/**
 * @return list<string>
 */
function keptPhotos(string $key): array
{
    return app(ListingRecords::class)->photos($key);
}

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
    expect($remote['title'])->toBe('Changed clinic title')
        // A listing that was already there is never waited for as a new one
        ->and(keptListing(settledKey('accounts/101', 'west')))->toBe(['listing' => 'locations/9']);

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
        ->and(keptPhotos('gbp-listings:photos:'.hash('sha256', 'locations/1')))->toBe(['https://uamshealth.com/logo.png']);

    $entry->set('title', 'Changed');
    $entry->saveQuietly();
    runListings('clinical_locations-west');

    expect(array_filter($google->writes(), static fn (array $request): bool => str_ends_with($request['url'], '/media')))->toHaveCount(1);
});

/** @return list<mixed> Addresses in the media uploads sent to one listing. */
function listingPhotoUploads(FakeTransport $google, string $listing): array
{
    return array_map(
        static fn (array $request): mixed => data_get(json_decode((string) $request['body'], true), 'sourceUrl'),
        ListingContent::sent($google, 'POST', '/'.$listing.'/media'),
    );
}

function clinicWithListingCover(): string
{
    config()->set('filesystems.disks.listing_photos', [
        'driver' => 'local',
        'root' => TemporaryPaths::make('listing-photos'),
        'url' => 'https://images.example.test',
    ]);
    $container = new AssetContainer;
    $container->handle('listing_photos');
    $container->disk('listing_photos');
    $container->save();

    $asset = new Asset;
    $asset->container($container);
    $asset->path('front.jpg');
    Collection::computed('clinical_locations', 'featured_image', static fn (): array => [$asset]);
    ListingContent::entry('clinical_locations', 'west', ['featured_image' => ['front.jpg']]);

    return 'https://images.example.test/front.jpg';
}

it('retries only the photo Google refused after accepting the first one', function (int $status): void {
    $logo = 'https://images.example.test/logo.png';
    $cover = clinicWithListingCover();
    config()->set('aether-listings-management.mapping.logo', $logo);

    $reply = new class
    {
        public bool $refuseCover = true;
    };
    $google = ListingContent::google(static fn (string $method, string $path, array $query, array $body): ?HttpResponse => match ([$method, $path]) {
        ['GET', '/v1/accounts'] => ListingContent::accounts('accounts/101'),
        ['GET', '/v1/accounts/101/locations'] => FakeTransport::json(['locations' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'West']]]),
        ['GET', '/v4/accounts/101/locations/1/media'] => FakeTransport::json(['mediaItems' => []]),
        ['PATCH', '/v1/locations/1'] => FakeTransport::json(['name' => 'locations/1']),
        ['POST', '/v4/accounts/101/locations/1/media'] => $reply->refuseCover && ($body['sourceUrl'] ?? null) === $cover
            ? FakeTransport::json(['error' => ['message' => 'Photo refused']], $status)
            : FakeTransport::json(['name' => 'media/1']),
        default => null,
    });

    if ($status === 429) {
        expect(fn (): ?int => runListings('clinical_locations-west'))->toThrow(RateLimitedException::class);
    } else {
        expect(runListings('clinical_locations-west'))->toBeNull();
    }

    $key = 'gbp-listings:photos:'.hash('sha256', 'locations/1');
    expect(listingPhotoUploads($google, 'locations/1'))->toBe([$logo, $cover])
        ->and(keptPhotos($key))->toBe([$logo]);

    $reply->refuseCover = false;
    expect(runListings('clinical_locations-west'))->toBeNull()
        ->and(listingPhotoUploads($google, 'locations/1'))->toBe([$logo, $cover, $cover])
        ->and(keptPhotos($key))->toBe([$logo, $cover]);
})->with(['refused' => 400, 'rate limited' => 429]);

it('uploads a photo-only change and gives a replacement listing its own photo history', function (): void {
    $first = 'https://images.example.test/first.png';
    $second = 'https://images.example.test/second.png';
    $cover = clinicWithListingCover();
    config()->set('aether-listings-management.mapping.logo', $first);
    $listing = 'locations/1';
    $google = ListingContent::google(static function (string $method, string $path) use (&$listing): ?HttpResponse {
        return match ([$method, $path]) {
            ['GET', '/v1/accounts'] => ListingContent::accounts('accounts/101'),
            ['GET', '/v1/accounts/101/locations'] => FakeTransport::json(['locations' => [['name' => $listing, 'storeCode' => 'west', 'title' => 'West']]]),
            ['GET', '/v4/accounts/101/'.$listing.'/media'] => FakeTransport::json(['mediaItems' => []]),
            ['POST', '/v4/accounts/101/'.$listing.'/media'] => FakeTransport::json(['name' => 'media/1']),
            ['PATCH', '/v1/'.$listing] => FakeTransport::json(['name' => $listing]),
            default => null,
        };
    });

    runListings('clinical_locations-west');
    $key = settledKey('accounts/101', 'west');
    $fingerprint = data_get(Cache::get($key), 'fingerprint');
    expect($fingerprint)->toBeString()->not->toBeEmpty()
        ->and(listingPhotoUploads($google, 'locations/1'))->toBe([$first, $cover]);

    config()->set('aether-listings-management.mapping.logo', $second);
    runListings('clinical_locations-west');
    expect(data_get(Cache::get($key), 'fingerprint'))->not->toBe($fingerprint)
        ->and(listingPhotoUploads($google, 'locations/1'))->toBe([$first, $cover, $second]);

    $listing = 'locations/2';
    app(ListingSyncRunner::class)->run('clinical_locations-west', recheck: true);
    expect(listingPhotoUploads($google, 'locations/2'))->toBe([$second, $cover])
        ->and(keptPhotos('gbp-listings:photos:'.hash('sha256', 'locations/2')))->toBe([$second, $cover])
        ->and(keptPhotos('gbp-listings:photos:'.hash('sha256', 'locations/1')))->toBe([$first, $cover, $second]);
});

it('sends no photos for a provider whose location entry is missing', function (): void {
    config()->set('aether-listings-management.mapping.logo', 'https://images.example.test/logo.png');
    jane(['clinical_locations-missing']);
    $google = ListingContent::listings([]);

    expect(runListings('people-jane'))->toBeNull()
        ->and($google->requests)->toBe([]);
});

function settledKey(string $account, string $storeCode): string
{
    return 'gbp-listings:settled:'.hash('sha256', $account.'/'.$storeCode);
}

/**
 * @param  list<string>  $locations
 * @param  array<string, mixed>  $fields
 */
function jane(array $locations, array $fields = []): Entry
{
    return ListingContent::entry('people', 'jane', $fields + ['clinical_role_query' => true, 'clinical_locations' => $locations] + ListingContent::personName());
}

it('holds its lock for two minutes', function (): void {
    ListingContent::listings([]);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('get')->once()->andReturnFalse();
    Cache::shouldReceive('lock')->once()->with('gbp-listings:sync-write', 120)->andReturn($lock);

    expect(runListings('clinical_locations-west'))->toBeInt();
});

it('keeps what a settled update sent, under the account and store code', function (): void {
    $entry = ListingContent::entry('clinical_locations', 'west');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]);
    $item = app(ListingSyncEntries::class)->items($entry)[0];

    runListings('clinical_locations-west');

    expect(Cache::get(settledKey('accounts/101', 'west')))->toBe([
        'fingerprint' => hash('sha256', json_encode(['accounts/101', $item], JSON_THROW_ON_ERROR)),
    ])->and(keptListing(settledKey('accounts/101', 'west')))->toBe(['listing' => 'locations/1'])
        ->and(keptPhotos('gbp-listings:photos:'.hash('sha256', 'locations/1')))->toBe([]);
});

it('writes the other listings of a provider when the first is in a silo that is off', function (): void {
    ListingContent::entry('organizations', 'partner');
    ListingContent::entry('clinical_locations', 'north', ['brand_organization_query' => true, 'brand_organization' => ['organizations-partner']]);
    ListingContent::entry('clinical_locations', 'west');
    jane(['clinical_locations-north', 'clinical_locations-west']);
    $google = ListingContent::listings(['accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old']]]);

    runListings('people-jane');

    expect(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1);
});

it('writes a changed listing that follows a settled one', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $person = jane(['clinical_locations-west']);
    $google = ListingContent::listings([
        'accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']],
    ]);
    runListings('clinical_locations-west');
    $person->set('bio_clinical_short', 'Updated provider bio.');
    $person->saveQuietly();

    runListings('clinical_locations-west');

    expect(ListingContent::sent($google, 'PATCH', '/locations/1'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(2);
});

it('writes the listings that follow one still awaited in the inventory', function (): void {
    ListingContent::entry('clinical_locations', 'east');
    ListingContent::entry('clinical_locations', 'west');
    jane(['clinical_locations-east', 'clinical_locations-west']);
    Cache::forever(settledKey('accounts/102', 'jane_east'), ['listing' => 'locations/9', 'awaiting_inventory' => true]);
    $google = ListingContent::listings(['accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']]]);

    expect(static fn (): ?int => runListings('people-jane'))->toThrow(RateLimitedException::class)
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1);
});

it('writes nothing to an account group it cannot see, and carries on with the others', function (): void {
    Log::spy();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    jane(['clinical_locations-west']);
    $google = ListingContent::listings(['accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']]]);

    expect(runListings('clinical_locations-west'))->toBeNull()
        ->and(ListingContent::sent($google, 'POST', '/locations'))->toBe([])
        ->and(ListingContent::sent($google, 'PATCH', '/locations/2'))->toHaveCount(1);
});

it('does not create a listing again once a settled one is gone', function (): void {
    $log = Log::spy();
    $entry = ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']]]);
    runListings('clinical_locations-west');
    $google = ListingContent::listings(['accounts/101' => []]);
    app()->forgetInstance(Client::class);
    $entry->set('title', 'Changed');
    $entry->saveQuietly();

    runListings('clinical_locations-west');

    expect(ListingContent::sent($google, 'POST', '/locations'))->toBe([]);
    $log->shouldHaveReceived('warning')->with('Listing sync needs review before writing.', ['entry' => 'clinical_locations-west', 'store_code' => 'west'])->once();
});

it('leaves the settled record as it is on a dry run', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']]]);
    Cache::forever(settledKey('accounts/101', 'west'), ['fingerprint' => 'earlier', 'listing' => 'locations/1']);
    config()->set('aether-listings-management.modes', ['uams' => 'dry-run']);

    runListings('clinical_locations-west');

    expect(Cache::get(settledKey('accounts/101', 'west')))->toBe(['fingerprint' => 'earlier', 'listing' => 'locations/1']);
});

it('creates within the configured daily budget, given as text', function (string $budget, int $creates): void {
    config()->set('aether-listings-management.create_budget', $budget);
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    $google = ListingContent::listings(['accounts/101' => []]);

    runListings('clinical_locations-west');

    expect(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount($creates);
})->with([['0', 0], ['1', 1]]);

it('keeps no record of a listing Google creates without a name', function (): void {
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    ListingContent::google(static fn (string $method, string $path): HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101'),
        $method === 'POST' => FakeTransport::json(['storeCode' => 'west']),
        default => FakeTransport::json(['locations' => []]),
    });

    runListings('clinical_locations-west');

    expect(Cache::has(settledKey('accounts/101', 'west')))->toBeFalse();
});

it('keeps each photo address once, and only addresses', function (): void {
    config()->set('aether-listings-management.mapping.logo', 'https://uamshealth.com/logo.png');
    ListingContent::entry('clinical_locations', 'west');
    $key = 'gbp-listings:photos:'.hash('sha256', 'locations/1');
    Cache::forever($key, [5, 'https://old.example.test/a.png', 'https://old.example.test/a.png']);
    ListingContent::google(static fn (string $method, string $path): HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101'),
        str_ends_with($path, '/media') && $method === 'GET' => FakeTransport::json(['mediaItems' => []]),
        str_ends_with($path, '/media') => FakeTransport::json(['name' => 'media/1']),
        $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => [['name' => 'locations/1', 'storeCode' => 'west']]]),
        default => FakeTransport::json(['name' => 'locations/1']),
    });

    runListings('clinical_locations-west');

    expect(keptPhotos($key))->toBe(['https://old.example.test/a.png', 'https://uamshealth.com/logo.png']);
});

it('does not create a listing again after the cache is cleared while the first is not yet in the inventory', function (): void {
    ListingContent::entry('clinical_locations', 'west', ListingContent::address() + ['google_business_profile_has_wheelchair_accessible_entrance' => true]);
    $google = ListingContent::google(static fn (string $method, string $path): HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101'),
        $path === '/v1/attributes' => FakeTransport::json(['attributeMetadata' => [['valueType' => 'BOOL', 'parent' => 'attributes/has_wheelchair_accessible_entrance']]]),
        $path === '/v1/accounts/101/locations' && $method === 'POST' => FakeTransport::json(['name' => 'locations/9']),
        $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => []]),
        $method === 'GET' => FakeTransport::json(['attributes' => []]),
        default => FakeTransport::json(['error' => ['message' => 'Per-minute limit']], 429),
    });
    $run = static fn (): ?int => runListings('clinical_locations-west');

    expect($run)->toThrow(RateLimitedException::class);
    expect(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount(1)
        ->and(keptListing(settledKey('accounts/101', 'west')))->toBe(['listing' => 'locations/9', 'awaiting_inventory' => true]);

    Cache::flush();

    expect($run)->toThrow(RateLimitedException::class);
    expect(ListingContent::sent($google, 'POST', '/locations'))->toHaveCount(1);
});

it('does not send a photo again after the cache is cleared', function (): void {
    config()->set('aether-listings-management.mapping.logo', 'https://uamshealth.com/logo.png');
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    $google = ListingContent::google(static fn (string $method, string $path): HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101'),
        str_ends_with($path, '/media') && $method === 'GET' => FakeTransport::json(['mediaItems' => []]),
        str_ends_with($path, '/media') => FakeTransport::json(['name' => 'media/1']),
        $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old']]]),
        default => FakeTransport::json(['name' => 'locations/1', 'attributes' => []]),
    });

    runListings('clinical_locations-west');
    Cache::flush();
    runListings('clinical_locations-west');

    expect(listingPhotoUploads($google, 'locations/1'))->toBe(['https://uamshealth.com/logo.png']);
});

it('takes over a record the cache holds and keeps it through a clear', function (): void {
    $key = settledKey('accounts/101', 'west');
    $photos = 'gbp-listings:photos:'.hash('sha256', 'locations/9');
    Cache::forever($key, ['fingerprint' => 'earlier', 'listing' => 'locations/9', 'awaiting_inventory' => true]);
    Cache::forever($photos, ['https://old.example.test/a.png']);

    expect(keptListing($key))->toBe(['listing' => 'locations/9', 'awaiting_inventory' => true])
        ->and(keptPhotos($photos))->toBe(['https://old.example.test/a.png']);

    Cache::flush();

    expect(keptListing($key))->toBe(['listing' => 'locations/9', 'awaiting_inventory' => true])
        ->and(keptPhotos($photos))->toBe(['https://old.example.test/a.png']);
});

it('stops the run rather than treat unreadable records as empty', function (): void {
    $path = Values::str(config('aether-listings-management.state_path'));
    mkdir($path, 0777, true);
    file_put_contents($path.'/listings.json', 'not json');

    expect(static fn (): array => keptListing('gbp-listings:settled:x'))->toThrow(RuntimeException::class)
        ->and(static fn (): array => keptPhotos('gbp-listings:photos:x'))->toThrow(RuntimeException::class);
});

it('keeps the records of other listings and each sent photo address once, and only addresses', function (): void {
    $records = app(ListingRecords::class);
    $records->keepListing('gbp-listings:settled:a', ['listing' => 'locations/1']);
    $records->keepListing('gbp-listings:settled:b', ['listing' => 'locations/2']);
    Cache::forever('gbp-listings:photos:a', [5, 'https://old.example.test/a.png', 'https://old.example.test/a.png', 'https://old.example.test/b.png']);

    expect(keptListing('gbp-listings:settled:a'))->toBe(['listing' => 'locations/1'])
        ->and(keptListing('gbp-listings:settled:b'))->toBe(['listing' => 'locations/2'])
        ->and(keptPhotos('gbp-listings:photos:a'))->toBe(['https://old.example.test/a.png', 'https://old.example.test/b.png']);
});

it('takes the kept name over an older one the cache still holds', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $google = ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']]]);
    app(ListingRecords::class)->keepListing(settledKey('accounts/101', 'west'), ['listing' => 'locations/1']);
    Cache::forever(settledKey('accounts/101', 'west'), ['fingerprint' => 'earlier', 'listing' => 'locations/8', 'awaiting_inventory' => true]);

    runListings('clinical_locations-west');

    expect(ListingContent::sent($google, 'PATCH', '/locations/1'))->toHaveCount(1);
});

it('drops an older record from the cache once a run by hand has written the listing', function (): void {
    $entry = ListingContent::entry('clinical_locations', 'west');
    ListingContent::listings(['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']]]);
    Cache::forever(settledKey('accounts/101', 'west'), ['listing' => 'locations/1']);

    iterator_to_array(app(ListingSyncRunner::class)->byHand([$entry], app(Silos::class), null));

    expect(Cache::has(settledKey('accounts/101', 'west')))->toBeFalse()
        ->and(keptListing(settledKey('accounts/101', 'west')))->toBe(['listing' => 'locations/1']);
});

it('writes a sent photo address once when the listing already has it', function (): void {
    config()->set('aether-listings-management.mapping.logo', 'https://uamshealth.com/logo.png');
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    $key = 'gbp-listings:photos:'.hash('sha256', 'locations/9');
    app(ListingRecords::class)->keepPhotos($key, ['https://uamshealth.com/logo.png']);
    ListingContent::google(static fn (string $method, string $path): HttpResponse => match (true) {
        $path === '/v1/accounts' => ListingContent::accounts('accounts/101'),
        str_ends_with($path, '/media') && $method === 'GET' => FakeTransport::json(['mediaItems' => []]),
        str_ends_with($path, '/media') => FakeTransport::json(['name' => 'media/1']),
        $path === '/v1/accounts/101/locations' && $method === 'POST' => FakeTransport::json(['name' => 'locations/9']),
        $path === '/v1/accounts/101/locations' => FakeTransport::json(['locations' => []]),
        default => FakeTransport::json(['name' => 'locations/9', 'attributes' => []]),
    });

    runListings('clinical_locations-west');

    // The file itself, because reading through the records leaves a repeat out
    $written = json_decode((string) file_get_contents(Values::str(config('aether-listings-management.state_path')).'/listings.json'), true);
    expect(data_get($written, 'photos.'.$key))->toBe(['https://uamshealth.com/logo.png']);
});
