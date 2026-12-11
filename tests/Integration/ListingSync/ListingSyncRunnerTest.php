<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SpecialHours;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingSyncTestCase;

uses(ListingSyncTestCase::class);

covers(
    ListingSyncEntries::class,
    ListingSyncRunner::class,
    ServiceProvider::class,
);

beforeEach(function (): void {
    foreach (['clinical_locations', 'people', 'organizations'] as $name) {
        $collection = Collection::make($name);
        $collection->sites(['default']);
        $collection->save();
    }

    config()->set([
        'app.url' => 'https://sync.example.test',
        'cache.default' => 'array',
        'aether-listings-management.production_host' => 'sync.example.test',
        'aether-listings-management.modes' => ['uams' => 'live'],
        'aether-listings-management.silos' => ['uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']]],
        'aether-listings-management.mapping.location.street' => 'street',
        'aether-listings-management.mapping.location.city' => 'city',
        'aether-listings-management.mapping.location.state' => 'state',
        'aether-listings-management.mapping.location.postal_code' => 'postal',
        'aether-listings-management.mapping.provider.name' => 'person_name',
        'aether-listings-management.mapping.provider.short_name' => 'person_name',
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'UAMS Health', 'url' => 'https://uamshealth.com/', 'locale' => 'en_US'],
    ]);
    Http::preventStrayRequests();
});

/** @param array<string, mixed> $fields */
function listingSyncFixture(string $collection, string $slug, array $fields = []): Entry
{
    $entry = new Entry;
    $entry->collection($collection);
    $entry->id($collection.'-'.$slug);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data($fields + ['title' => ucfirst($slug)]);
    $entry->saveQuietly();

    return $entry;
}

/** @param array<string, list<array<string, mixed>>> $groups */
function fakeListingSyncGoogle(array $groups, int $patchStatus = 200): void
{
    Http::fake(static function (Request $request) use ($groups, &$patchStatus) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/token') {
            return Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]);
        }

        if ($path === '/v1/accounts') {
            return Http::response(['accounts' => array_map(
                static fn (string $account): array => ['name' => $account, 'type' => 'LOCATION_GROUP'],
                array_keys($groups),
            )]);
        }

        if (\is_string($path) && preg_match('~\A/v1/(accounts/[0-9]+)/locations\z~', $path, $match) === 1) {
            if ($request->method() === 'POST') {
                return Http::response(['name' => 'locations/100']);
            }

            return Http::response(['locations' => $groups[$match[1]] ?? []]);
        }

        if (\is_string($path)) {
            foreach ($groups as $listings) {
                foreach ($listings as $listing) {
                    if ($path === '/v1/'.Values::str($listing['name'] ?? null)) {
                        if ($request->method() === 'PATCH' && $patchStatus !== 200) {
                            $failed = Http::response(['error' => ['message' => 'Per-minute limit']], $patchStatus);
                            $patchStatus = 200;

                            return $failed;
                        }

                        return Http::response($listing);
                    }
                }
            }
        }

        throw new RuntimeException('Unexpected Google request '.$request->url());
    });
}

/** @return array{text: string} */
function listingSyncPersonName(): array
{
    return ['text' => 'Jane Doe'];
}

it('does not contact Google when the listing mode is off', function (): void {
    config()->set('aether-listings-management.modes', []);
    $clinic = listingSyncFixture('clinical_locations', 'west');
    Http::fake([]);

    expect(app(ListingSyncRunner::class)->run('missing-entry'))->toBeNull()
        ->and(app(ListingSyncRunner::class)->run(Values::str($clinic->id())))->toBeNull();
    Http::assertNothingSent();
});

it('uses the review match for the same provider listing and skips unchanged settled inputs', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    $person = listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/102/locations/2'))
        ->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-jane']);

    $runner = app(ListingSyncRunner::class);
    $runner->run('people-jane');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2')
        && str_starts_with(Values::str($request['websiteUri']), 'https://uamshealth.com/provider/jane/'));
    $count = Http::recorded()->count();
    $key = 'gbp-listings:settled:'.hash('sha256', 'accounts/102/jane_west');
    $entryItem = app(ListingSyncEntries::class)->items($person)[0];
    expect(Cache::get($key))->toBe([
        'fingerprint' => hash('sha256', json_encode(['accounts/102', $entryItem], JSON_THROW_ON_ERROR)),
        'listing' => 'locations/2',
    ]);

    $runner->run('people-jane');
    Http::assertSentCount($count);

    $person->set('bio_clinical_short', 'Updated provider bio.');
    $person->saveQuietly();

    $runner->run('people-jane');
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(2);
});

it('lets updates through while a create is paused and returns the exact resume time', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('clinical_locations', 'east', ['street' => '1 Main St', 'city' => 'Little Rock', 'state' => 'AR', 'postal' => '72201']);
    $person = listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    $items = app(ListingSyncEntries::class)->items($person);
    expect(array_column($items, 'storeCode'))->toBe(['jane_east', 'jane_west'])
        ->and($items[0]->fields)->toHaveKeys(['title', 'storefrontAddress', 'categories']);

    $resume = time() + 120;
    app(CreateQuotaStore::class)->pauseUntil($resume);
    $runner = app(ListingSyncRunner::class);
    expect($runner->run('people-jane'))->toBe($resume)
        ->and(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(1);

    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/locations'));
    app(CreateQuotaStore::class)->pauseUntil(0);
    expect($runner->run('people-jane'))->toBeNull();
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && ($request->data()['storeCode'] ?? null) === 'jane_east');
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(1);
});

it('waits for the shared lock and repeats dry runs off the production host without writing', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    $clinic = listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $stateKey = 'gbp-listings:settled:'.hash('sha256', 'accounts/101/west');
    $settled = ['fingerprint' => 'from-an-earlier-live-run', 'listing' => 'locations/1'];
    Cache::forever($stateKey, $settled);
    fakeListingSyncGoogle([
        'accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west']],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west']],
    ]);

    expect(array_column(app(ListingSyncEntries::class)->items($clinic), 'storeCode'))->toBe(['west', 'jane_west']);

    $lock = Cache::lock(ListingSyncRunner::LOCK, 60);
    expect($lock->get())->toBeTrue();
    try {
        $before = time();
        $resume = app(ListingSyncRunner::class)->run('clinical_locations-west');
        expect($resume)->toBeGreaterThanOrEqual($before + 15)->toBeLessThanOrEqual(time() + 15);
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }

    $runner = app(ListingSyncRunner::class);
    $runner->run('clinical_locations-west');

    $count = Http::recorded()->count();
    $runner->run('clinical_locations-west');
    expect(Http::recorded()->count())->toBeGreaterThan($count);
    expect(Cache::get($stateKey))->toBe($settled);
    Http::assertNotSent(static fn (Request $request): bool => in_array($request->method(), ['PATCH', 'DELETE'], true)
        || ($request->method() === 'POST' && str_contains($request->url(), '/locations')));
});

it('lets another worker recover the sync lock after two minutes', function (): void {
    config()->set('aether-listings-management.modes.uams', 'dry-run');
    listingSyncFixture('clinical_locations', 'west');
    Date::setTestNow('2026-07-01 12:00:00 UTC');
    Http::fake(static fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
        '/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
        '/v1/accounts' => Http::response(['accounts' => []]),
        default => throw new RuntimeException('Unexpected Google request '.$request->url()),
    });
    Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
        if ($request->getUri()->getPath() === '/v1/accounts') {
            Date::setTestNow('2026-07-01 12:01:59 UTC');
            expect(Cache::lock(ListingSyncRunner::LOCK)->get())->toBeFalse();
            Date::setTestNow('2026-07-01 12:02:00 UTC');
            $nextWorker = Cache::lock(ListingSyncRunner::LOCK);
            expect($nextWorker->get())->toBeTrue();
            $nextWorker->release();
        }

        return $request;
    });
    try {
        expect(app(ListingSyncRunner::class)->run('clinical_locations-west'))->toBeNull();
        Http::assertSentCount(2);
    } finally {
        Date::setTestNow();
    }
});

it('makes no Google request for an excluded clinic or a provider barred at that clinic', function (): void {
    listingSyncFixture('clinical_locations', 'west', [
        'google_business_profile_exclude_query' => true,
        'google_business_profile_exclude_providers_query' => true,
    ]);
    listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    Http::fake([]);

    $runner = app(ListingSyncRunner::class);
    expect($runner->run('clinical_locations-west'))->toBeNull()
        ->and($runner->run('people-jane'))->toBeNull();
    Http::assertNothingSent();
});

it('retries a rate-limited update without settling its inputs', function (): void {
    listingSyncFixture('clinical_locations', 'west');
    $groups = ['accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']]];
    fakeListingSyncGoogle($groups, 429);
    $runner = app(ListingSyncRunner::class);

    expect(static fn (): ?int => $runner->run('clinical_locations-west'))->toThrow(RateLimitedException::class);
    expect($runner->run('clinical_locations-west'))->toBeNull();
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(2);
});

it('applies a configured zero budget to new listings while continuing to update existing ones', function (): void {
    config()->set('aether-listings-management.create_budget', '0');
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('clinical_locations', 'east', listingRetryAddress());
    listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-east', 'clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    expect(app(ListingSyncRunner::class)->run('people-jane'))->toBe(CreateQuota::nextReset(time()));
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/locations'));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2'));
});

it('returns the earliest retry when two pending creates get different pauses', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    listingSyncFixture('clinical_locations', 'east', listingRetryAddress());
    listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west', 'clinical_locations-east'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle(['accounts/102' => []]);
    $soon = time() + 120;
    $later = $soon + 60;
    $quota = Mockery::mock(CreateQuotaStore::class);
    // Each create reads the shared pause for the deadline, then again for its explanation.
    $quota->shouldReceive('pausedUntil')->times(4)->andReturn($later, $later, $soon, $soon);
    app()->instance(CreateQuotaStore::class, $quota);

    expect(app(ListingSyncRunner::class)->run('people-jane'))->toBe($soon);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/locations'));
});

it('continues with a valid listing when the other account has disappeared', function (): void {
    $clinic = listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    $log = Log::spy();
    fakeListingSyncGoogle([
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);

    expect(app(ListingSyncRunner::class)->run(Values::str($clinic->id())))->toBeNull();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/locations'));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2'));
    $log->shouldHaveReceived('warning')->once()->with('Listing sync needs review before writing.', [
        'entry' => 'clinical_locations-west',
        'store_code' => 'west',
    ]);
});

it('never recreates a previously settled listing that disappears from the same account', function (): void {
    $clinic = listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    $runner = app(ListingSyncRunner::class);
    $inventory = [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title']];
    fakeListingRetryGoogle(static function (Request $request) use (&$inventory) {
        return match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
            ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => $inventory]),
            ['/v1/locations/1', 'PATCH'] => Http::response(['name' => 'locations/1']),
            default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
        };
    });
    expect($runner->run('clinical_locations-west'))->toBeNull();

    $clinic->set('title', 'Edited clinic');
    $clinic->saveQuietly();

    $inventory = [];

    expect($runner->run('clinical_locations-west'))->toBeNull();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/locations'));
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'GET'
        && str_contains($request->url(), '/accounts/101/locations')))->toHaveCount(2);
});

it('continues later listing updates while an accepted create is missing from inventory', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    Cache::forever('gbp-listings:settled:'.hash('sha256', 'accounts/101/west'), [
        'listing' => 'locations/1',
        'awaiting_inventory' => true,
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old title']],
    ]);
    $runner = app(ListingSyncRunner::class);

    expect(static fn (): ?int => $runner->run('clinical_locations-west'))->toThrow(RateLimitedException::class);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/locations'));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2'));
});

it('continues scanning when an already settled listing comes before an edited one', function (): void {
    $clinic = listingSyncFixture('clinical_locations', 'west');
    $provider = listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/101' => [['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old clinic title']],
        'accounts/102' => [['name' => 'locations/2', 'storeCode' => 'jane_west', 'title' => 'Old provider title']],
    ]);
    $runner = app(ListingSyncRunner::class);
    expect($runner->run(Values::str($clinic->id())))->toBeNull();
    $provider->set('bio_clinical_short', 'Edited provider biography');
    $provider->saveQuietly();

    expect($runner->run(Values::str($clinic->id())))->toBeNull();

    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/1')))->toHaveCount(1)
        ->and(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'
            && str_contains($request->url(), '/locations/2')))->toHaveCount(2);
});

it('skips an off silo and updates a provider listing in a different active silo', function (): void {
    config()->set([
        'aether-listings-management.silos' => [
            'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
            'east' => ['brand' => 'east', 'accounts' => ['location' => 'accounts/201', 'provider' => 'accounts/202']],
        ],
        'aether-listings-management.modes' => ['uams' => 'off', 'east' => 'live'],
    ]);
    listingSyncFixture('organizations', 'east');
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('clinical_locations', 'east', [
        'brand_organization_query' => true,
        'brand_organization' => ['organizations-east'],
    ]);
    listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west', 'clinical_locations-east'],
        'person_name' => listingSyncPersonName(),
    ]);
    fakeListingSyncGoogle([
        'accounts/102' => [['name' => 'locations/1', 'storeCode' => 'jane_west', 'title' => 'Old title']],
        'accounts/202' => [['name' => 'locations/2', 'storeCode' => 'jane_east', 'title' => 'Old title']],
    ]);

    expect(app(ListingSyncRunner::class)->run('people-jane'))->toBeNull();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/1'));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/locations/2'));
});

it('remembers an accepted listing photo between different versions of a saved entry', function (): void {
    $logo = 'https://example.test/logo.png';
    config()->set('aether-listings-management.mapping.logo', $logo);
    $clinic = listingSyncFixture('clinical_locations', 'west');
    $remote = ['name' => 'locations/1', 'storeCode' => 'west', 'title' => 'Old title'];
    $photoKey = 'gbp-listings:photos:'.hash('sha256', 'locations/1');
    $oldPhoto = 'https://example.test/old.png';
    Cache::forever($photoKey, [$oldPhoto, null, $oldPhoto]);
    fakeListingRetryGoogle(static function (Request $request) use (&$remote) {
        return match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
            ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => [$remote]]),
            ['/v1/locations/1', 'PATCH'] => Http::response($remote = array_replace($remote, $request->data())),
            ['/v4/accounts/101/locations/1/media', 'GET'] => Http::response(['mediaItems' => []]),
            ['/v4/accounts/101/locations/1/media', 'POST'] => Http::response(['name' => 'media/1']),
            default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
        };
    });
    $runner = app(ListingSyncRunner::class);
    expect($runner->run('clinical_locations-west'))->toBeNull();

    $clinic->set('title', 'Edited clinic');
    $clinic->saveQuietly();

    expect($runner->run('clinical_locations-west'))->toBeNull();
    expect($remote['title'])->toBe('Edited clinic')
        ->and(Http::recorded(static fn (Request $request): bool => $request->method() === 'POST'
            && parse_url($request->url(), PHP_URL_PATH) === '/v4/accounts/101/locations/1/media'))->toHaveCount(1);
    expect(Cache::get($photoKey))->toBe([$oldPhoto, $logo]);
});

it('does not settle an unnamed Google listing or look up photo history without an ID', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    $stateKey = 'gbp-listings:settled:'.hash('sha256', 'accounts/101/west');
    $photoKey = 'gbp-listings:photos:'.hash('sha256', '');
    Event::fake([CacheMissed::class]);
    $log = Log::spy();
    fakeListingRetryGoogle(static fn (Request $request) => match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
        ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => [['storeCode' => 'west']]]),
        default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
    });

    expect(app(ListingSyncRunner::class)->run('clinical_locations-west'))->toBeNull();
    expect(Cache::get($stateKey))->toBeNull();
    Event::assertNotDispatched(CacheMissed::class, static fn (CacheMissed $event): bool => $event->key === $photoKey);
    $log->shouldHaveReceived('info', ['Listing sync outcome.', Mockery::on(static fn (mixed $context): bool => is_array($context)
        && ($context['entry'] ?? null) === 'clinical_locations-west'
        && ($context['store_code'] ?? null) === 'west'
        && ($context['action'] ?? null) === 'review')])->once();
});

it('does not cache a successful create as settled until Google gives it a name', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    fakeListingRetryGoogle(static fn (Request $request) => match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
        ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => []]),
        ['/v1/accounts/101/locations', 'POST'] => Http::response([]),
        default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
    });

    expect(app(ListingSyncRunner::class)->run('clinical_locations-west'))->toBeNull();
    expect(Cache::get('gbp-listings:settled:'.hash('sha256', 'accounts/101/west')))->toBeNull();
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/accounts/101/locations'));
});

/** @return array{street: string, city: string, state: string, postal: string} */
function listingRetryAddress(): array
{
    return ['street' => '1 Main St', 'city' => 'Little Rock', 'state' => 'AR', 'postal' => '72201'];
}

function fakeListingRetryGoogle(Closure $listingRequest): void
{
    Http::fake(static fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
        '/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
        '/v1/accounts' => Http::response(['accounts' => [['name' => 'accounts/101', 'type' => 'LOCATION_GROUP']]]),
        '/v1/attributes' => Http::response(['attributeMetadata' => [
            ['valueType' => 'BOOL', 'parent' => 'attributes/has_wheelchair_accessible_entrance'],
        ]]),
        default => $listingRequest($request),
    });
}

it('does not create again while a partially configured listing is missing from Google inventory', function (): void {
    listingSyncFixture('clinical_locations', 'west', listingRetryAddress() + [
        'google_business_profile_has_wheelchair_accessible_entrance' => true,
    ]);
    $inventory = new class
    {
        public ?string $visibleName = null;

        /** @var array<array-key, mixed> */
        public array $created = [];
    };
    fakeListingRetryGoogle(static function (Request $request) use ($inventory) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/accounts/101/locations') {
            if ($request->method() === 'POST') {
                $inventory->created = $request->data() + ['name' => 'locations/9'];

                return Http::response(['name' => 'locations/9']);
            }

            return Http::response(['locations' => $inventory->visibleName === null ? [] : [['name' => $inventory->visibleName] + $inventory->created]]);
        }

        if ($path === '/v1/locations/9/attributes') {
            if ($request->method() === 'GET') {
                return Http::response(['attributes' => []]);
            }
            if ($inventory->visibleName === null) {
                return Http::response(['error' => ['message' => 'Per-minute limit']], 429);
            }

            return Http::response([]);
        }

        throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url());
    });

    $runner = app(ListingSyncRunner::class);
    $run = static fn (): ?int => $runner->run('clinical_locations-west');
    $isCreate = static fn (Request $request): bool => $request->method() === 'POST' && ($request->data()['storeCode'] ?? null) === 'west';
    $isAttributeUpdate = static fn (Request $request): bool => $request->method() === 'PATCH'
        && parse_url($request->url(), PHP_URL_PATH) === '/v1/locations/9/attributes';
    $log = Log::spy();
    expect($run)->toThrow(RateLimitedException::class);
    expect($run)->toThrow(RateLimitedException::class);
    expect(Http::recorded($isCreate))->toHaveCount(1);
    $log->shouldHaveReceived('info', ['New listing is not yet visible in Google inventory.', [
        'entry' => 'clinical_locations-west',
        'store_code' => 'west',
    ]])->once();

    $inventory->visibleName = 'locations/99';
    expect($run())->toBeNull();
    expect(Http::recorded($isAttributeUpdate))->toHaveCount(1);

    $inventory->visibleName = 'locations/9';
    expect($run())->toBeNull();
    expect(Http::recorded($isAttributeUpdate))->toHaveCount(2)
        ->and(Http::recorded($isCreate))->toHaveCount(1);
    $count = Http::recorded()->count();
    expect($run())->toBeNull();
    Http::assertSentCount($count);
});

it('repairs a partial update after an editor restores the previously settled title', function (): void {
    $entry = listingSyncFixture('clinical_locations', 'west', listingRetryAddress());
    $item = app(ListingSyncEntries::class)->items($entry)[0];
    $remote = $item->fields + ['name' => 'locations/9', 'storeCode' => 'west'];
    $previousTitle = $remote['title'];
    fakeListingRetryGoogle(static function (Request $request) use (&$remote) {
        return match ([parse_url($request->url(), PHP_URL_PATH), $request->method()]) {
            ['/v1/accounts/101/locations', 'GET'] => Http::response(['locations' => [$remote]]),
            ['/v1/locations/9/attributes', 'GET'] => Http::response(['attributes' => []]),
            ['/v1/locations/9', 'PATCH'] => Http::response($remote = array_replace($remote, $request->data())),
            ['/v1/locations/9/attributes', 'PATCH'] => Http::response(['error' => ['message' => 'Per-minute limit']], 429),
            default => throw new RuntimeException('Unexpected Google listing request '.$request->method().' '.$request->url()),
        };
    });

    $runner = app(ListingSyncRunner::class);
    $run = static fn (): ?int => $runner->run('clinical_locations-west');
    expect($run())->toBeNull();
    $count = Http::recorded()->count();
    expect($run())->toBeNull();
    Http::assertSentCount($count);

    $entry->set('title', 'Changed clinic title');
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', true);
    $entry->saveQuietly();

    expect($run)->toThrow(RateLimitedException::class);
    expect($remote['title'])->toBe('Changed clinic title');
    expect(Cache::get('gbp-listings:settled:'.hash('sha256', 'accounts/101/west')))
        ->toBe(['listing' => 'locations/9']);

    $entry->set('title', $previousTitle);
    $entry->set('google_business_profile_has_wheelchair_accessible_entrance', null);
    $entry->saveQuietly();

    expect($run())->toBeNull();
    expect($remote['title'])->toBe($previousTitle);
    expect(Http::recorded(static fn (Request $request): bool => $request->method() === 'PATCH'
        && parse_url($request->url(), PHP_URL_PATH) === '/v1/locations/9'))->toHaveCount(2);
});

it('blocks a live provider write if the health site would change the public provider URL', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'UAMS Health', 'url' => 'https://sync.example.test/health/', 'locale' => 'en_US'],
    ]);
    listingSyncFixture('clinical_locations', 'west');
    listingSyncFixture('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    Http::fake([]);
    $log = Log::spy();

    expect(app(ListingSyncRunner::class)->run('people-jane'))->toBeNull();
    Http::assertNothingSent();
    $log->shouldHaveReceived('warning', ['Provider listing sync needs the configured public root.', ['entry' => 'people-jane']])->once();
});

it('builds a preview provider URL when the live host check puts the sync in dry-run mode', function (): void {
    config()->set([
        'aether-listings-management.production_host' => 'production.example.test',
        'aether-listings-management.mapping.tracking' => [],
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Preview', 'url' => 'https://preview.example.test/care/', 'locale' => 'en_US'],
    ]);
    listingSyncFixture('clinical_locations', 'west');
    $provider = listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);

    expect(app(ListingSyncEntries::class)->items($provider)[0]->fields['websiteUri'])
        ->toBe('https://preview.example.test/care/provider/jane/');
});

it('uses the configured collections, relationship and public root without an eligibility binding', function (): void {
    config()->set([
        'aether-listings-management.listing_sync.location_collection' => 'practices',
        'aether-listings-management.listing_sync.provider_collection' => 'clinicians',
        'aether-listings-management.listing_sync.provider_locations_field' => 'practices',
        'aether-listings-management.listing_sync.public_site' => 'care',
        'aether-listings-management.listing_sync.public_root' => 'https://care.example.test/health/',
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'care' => ['name' => 'Care', 'url' => 'https://care.example.test/health/', 'locale' => 'en_US'],
    ]);
    config()->set('aether-listings-management.mapping.tracking', []);
    foreach (['practices', 'clinicians'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default']);
        $collection->save();
    }
    $practice = listingSyncFixture('practices', 'east');
    $clinician = listingSyncFixture('clinicians', 'jane', [
        'practices' => ['practices-east'],
        'person_name' => listingSyncPersonName(),
    ]);
    $ignored = listingSyncFixture('people', 'unused', ['practices' => ['practices-east']]);

    $entries = app(ListingSyncEntries::class);
    $listings = $entries->items($practice);
    expect(array_column($listings, 'storeCode'))->toBe(['east', 'jane_east'])
        ->and($entries->items($clinician)[0]->fields['websiteUri'] ?? null)->toBe('https://care.example.test/health/provider/jane/')
        ->and($entries->items($ignored))->toBe([]);

    app()->instance(ProviderEligibility::class, new class implements ProviderEligibility
    {
        public function qualifies(Entry $provider): bool
        {
            return false;
        }
    });
    expect(app(ListingSyncEntries::class)->items($clinician))->toBe([]);
});

it('normalizes a public provider site with trailing slashes before checking the live root', function (): void {
    config()->set('aether-listings-management.mapping.tracking', []);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => 'https://uamshealth.com/', 'locale' => 'en_US'],
    ]);
    listingSyncFixture('clinical_locations', 'west');
    $person = listingSyncFixture('people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'person_name' => listingSyncPersonName(),
    ]);
    $original = URL::isEnforcingTrailingSlashes();
    URL::enforceTrailingSlashes();
    try {
        expect(app(ListingSyncEntries::class)->items($person)[0]->fields['websiteUri'])
            ->toBe('https://uamshealth.com/provider/jane/');
    } finally {
        URL::enforceTrailingSlashes($original);
    }
});

it('omits special hours without a host source and uses the rows supplied by a host', function (): void {
    $today = SpecialHours::today();
    $rows = [['type' => 'holiday', 'rules' => [['date' => $today, 'status' => 'closed']]]];
    $location = listingSyncFixture('clinical_locations', 'east', [
        'regular_hours' => [['days' => ['monday'], 'status' => 'open_24h']],
        'special_hours' => [],
    ]);

    $item = app(ListingSyncEntries::class)->items($location)[0];
    expect($item->fields)->toHaveKey('regularHours')->not->toHaveKey('specialHours');

    app()->instance(SpecialHoursSource::class, new class($rows) implements SpecialHoursSource
    {
        /** @param array<array-key, mixed> $rows */
        public function __construct(private array $rows) {}

        /** @return array<array-key, mixed> */
        public function forLocation(Entry $location): array
        {
            return $this->rows;
        }
    });
    $expected = SpecialHours::fromRows($rows, $today);
    expect($expected['specialHourPeriods'])->toHaveCount(1);
    expect(app(ListingSyncEntries::class)->items($location)[0]->fields['specialHours'] ?? null)->toBe($expected);
});
