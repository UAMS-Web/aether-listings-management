<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\InMemoryCreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\CacheCreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\HttpClientTransport;
use UAMSWeb\Aether\People\ListingsManagement\Listings\DispatchListingSync;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EntryReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EveryProviderQualifies;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * What the add-on binds for the listing sync where the site binds nothing.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingBindingsTest.php
 */
covers(ServiceProvider::class);

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::listings([]);
    app()->forgetInstance(ProviderEligibility::class);
});

it('binds the transport and the quota store the sync reaches Google through', function (): void {
    app()->forgetInstance(Transport::class);
    app()->forgetInstance(CreateQuotaStore::class);

    expect(app(Transport::class))->toBeInstanceOf(HttpClientTransport::class)
        ->and(app(CreateQuotaStore::class))->toBeInstanceOf(CacheCreateQuotaStore::class);
});

it('binds each part of the listing sync', function (): void {
    expect(app(ProviderEligibility::class))->toBeInstanceOf(EveryProviderQualifies::class)
        ->and(app(ReviewListingLookup::class))->toBeInstanceOf(EntryReviewListingLookup::class)
        ->and(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'nowhere'))->toBeNull()
        ->and(app(ListingSyncEntries::class)->items(ListingContent::entry('clinical_locations', 'west'))[0]->storeCode)->toBe('west');
});

it('runs a live silo as it is only on the production host', function (): void {
    expect(app(Silos::class)->mode('uams'))->toBe(Mode::Live);

    config()->set('aether-listings-management.production_host', 'other.example.test');

    expect(app(Silos::class)->mode('uams'))->toBe(Mode::DryRun);
});

it("hands the site's special hours source to the mapping", function (): void {
    app()->instance(SpecialHoursSource::class, new class implements SpecialHoursSource
    {
        public function rowsFor(Entry $location, mixed $rows): mixed
        {
            return [];
        }
    });
    $clinic = ListingContent::entry('clinical_locations', 'west', ['regular_hours' => [
        ['type' => 'weekday', 'days' => ['monday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [['type' => 'new_set', 'open' => '08:00', 'close' => '17:00']]],
    ]]);

    expect(app(ListingSyncEntries::class)->items($clinic)[0]->fields)->toHaveKey('specialHours');
});

it('builds a working client from the configuration alone', function (): void {
    app()->forgetInstance(Client::class);
    app()->forgetInstance(Transport::class);

    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return str_contains($request->url(), 'oauth2') ? Http::response(['access_token' => 'test-token']) : Http::response(['categories' => []]);
    });

    app(Client::class)->categories();

    expect(app(Credentials::class)->isComplete())->toBeTrue()
        ->and($bodies[0])->toContain('client_secret=secret&refresh_token=refresh');
});

it("keeps a site's own transport, quota store and credentials", function (): void {
    $transport = new FakeTransport;
    $store = new InMemoryCreateQuotaStore;
    $credentials = new Credentials('a', 'b', 'c');
    app()->instance(Transport::class, $transport);
    app()->instance(CreateQuotaStore::class, $store);
    app()->instance(Credentials::class, $credentials);

    new ReflectionMethod(ServiceProvider::class, 'bindListingSync')->invoke(app()->getProvider(ServiceProvider::class));

    expect(app(Transport::class))->toBe($transport)
        ->and(app(CreateQuotaStore::class))->toBe($store)
        ->and(app(Credentials::class))->toBe($credentials);
});

it('listens for no entry event where the sync is switched off', function (): void {
    $listeners = Event::getRawListeners();

    foreach ([EntrySaved::class, EntryScheduleReached::class] as $event) {
        expect($listeners[$event] ?? [])->not->toContain(DispatchListingSync::class);
    }
});

it('takes the reason a site is not production from its settings', function (): void {
    config()->set('aether-listings-management.production_host', '');

    expect(app(Silos::class)->isProduction)->toBeFalse()
        ->and(app(Silos::class)->notProduction)->toBe('BUSINESS_PROFILE_PRODUCTION_HOST is not set')
        ->and(app(ProductionCheck::class)->reason)->toBe('BUSINESS_PROFILE_PRODUCTION_HOST is not set');
});

it('runs a live silo as a dry run for a copy that kept the URL, the host and the credentials', function (?string $marker, string $reason): void {
    config()->set('aether-listings-management.production_marker', $marker === null ? '' : ($marker === '' ? sys_get_temp_dir().'/alm-no-such-marker' : ListingContent::marker($marker)));

    expect(app(Silos::class)->mode('uams'))->toBe(Mode::DryRun)
        ->and(app(Silos::class)->notProduction)->toBe($reason)
        ->and(app(ProductionCheck::class)->fix)->toContain('put the line '.str_replace('\\', '/', base_path()).' in a file');
})->with([
    'with no marker set' => [null, 'BUSINESS_PROFILE_PRODUCTION_MARKER is not set'],
    'with a marker file that is not there' => ['', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not exist or cannot be read'],
    'with a marker that names another folder' => ['/home/another-site', 'the file BUSINESS_PROFILE_PRODUCTION_MARKER names does not name this folder'],
]);

it('runs a live silo as a dry run while the marker is inside the site\'s folder', function (): void {
    $inside = base_path('alm-marker-'.bin2hex(random_bytes(4)));
    file_put_contents($inside, base_path());
    config()->set('aether-listings-management.production_marker', $inside);

    try {
        expect(app(Silos::class)->mode('uams'))->toBe(Mode::DryRun)
            ->and(app(Silos::class)->notProduction)->toBe('the file BUSINESS_PROFILE_PRODUCTION_MARKER names is inside the site\'s folder');
    } finally {
        unlink($inside);
    }
});

it('writes as live where the marker names the site\'s folder', function (): void {
    expect(app(Silos::class)->mode('uams'))->toBe(Mode::Live)
        ->and(app(Silos::class)->notProduction)->toBe('');
});
