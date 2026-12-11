<?php

declare(strict_types=1);

use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Photo;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SpecialHours;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EveryProviderQualifies;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The listings a saved entry asks for.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingSyncEntriesTest.php
 */
covers(ListingSyncEntries::class, EveryProviderQualifies::class);

beforeEach(function (): void {
    ListingContent::site();
});

/** @return list<SyncItem> */
function listingItems(EntryItem $entry): array
{
    return app(ListingSyncEntries::class)->items($entry);
}

/** @return list<string> */
function codes(EntryItem $entry): array
{
    return array_column(listingItems($entry), 'storeCode');
}

/**
 * A clinic with open hours on record, so its listing states them.
 *
 * @param  array<string, mixed>  $fields
 */
function openClinic(array $fields = []): EntryItem
{
    return ListingContent::entry('clinical_locations', 'west', $fields + ['regular_hours' => [
        ['type' => 'weekday', 'days' => ['monday'], 'service_mode' => 'in_person', 'status' => 'open', 'time_span' => [['type' => 'new_set', 'open' => '08:00', 'close' => '17:00']]],
    ]]);
}

it('gives every provider a listing where the site binds no rule', function (): void {
    app()->forgetInstance(ProviderEligibility::class);
    app()->bind(ProviderEligibility::class, EveryProviderQualifies::class);
    openClinic();

    expect(codes(ListingContent::entry('people', 'john', ['clinical_locations' => ['clinical_locations-west']])))->toBe(['john_west']);
});

it('leaves special hours out where the site binds no source for them', function (): void {
    $clinic = openClinic(['special_hours' => [['type' => 'holiday', 'enabled' => true]]]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $items = listingItems($clinic);

    expect($items)->toHaveCount(2)
        ->and($items[0]->fields)->toHaveKey('regularHours')->not->toHaveKey('specialHours')
        ->and($items[1]->fields)->not->toHaveKey('specialHours');
});

it("states the special hours the site's source merges from the mapped field", function (): void {
    config()->set('aether-listings-management.mapping.location.special_hours', 'holiday_hours');
    $source = new class implements SpecialHoursSource
    {
        public function rowsFor(EntryItem $location, mixed $rows): mixed
        {
            // The host adds a closure to the rows the entry holds
            $closure = ['type' => 'holiday', 'enabled' => true, 'rules' => [['type' => 'rule', 'date' => $location->get('closure_date'), 'service_mode' => 'in_person', 'status' => 'closed']]];

            return [...(is_array($rows) ? $rows : []), $closure];
        }
    };
    app()->instance(SpecialHoursSource::class, $source);
    $today = new DateTimeImmutable(SpecialHours::today());
    [$first, $second] = [$today->modify('+3 days'), $today->modify('+5 days')];
    $clinic = openClinic([
        'closure_date' => $second->format('Y-m-d'),
        'holiday_hours' => [['type' => 'holiday', 'enabled' => true, 'rules' => [['type' => 'rule', 'date' => $first->format('Y-m-d'), 'service_mode' => 'in_person', 'status' => 'closed']]]],
    ]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $closed = static fn (DateTimeImmutable $date): array => ['startDate' => ['year' => (int) $date->format('Y'), 'month' => (int) $date->format('n'), 'day' => (int) $date->format('j')], 'closed' => true];
    $expected = ['specialHourPeriods' => [$closed($first), $closed($second)]];
    $items = listingItems($clinic);

    expect($items)->toHaveCount(2)
        ->and($items[0]->fields['specialHours'] ?? null)->toBe($expected)
        ->and($items[1]->fields['specialHours'] ?? null)->toBe($expected);
});

it("leaves the site's own bindings in place", function (): void {
    $contracts = [Client::class, Silos::class, ProviderEligibility::class, ListingEntryMatcher::class, ListingSyncEntries::class, ReviewListingLookup::class];
    $theirs = [];

    foreach ($contracts as $contract) {
        $theirs[$contract] = Mockery::mock();
        app()->instance($contract, $theirs[$contract]);
    }

    $provider = app()->getProvider(ServiceProvider::class);
    new ReflectionMethod(ServiceProvider::class, 'bindListingSync')->invoke($provider);

    foreach ($contracts as $contract) {
        expect(app($contract))->toBe($theirs[$contract], $contract);
    }
});

it('lists nothing for an entry that is unpublished or of another collection', function (): void {
    ListingContent::collections('pages');
    openClinic();

    expect(listingItems(ListingContent::entry('pages', 'about', ['clinical_locations' => ['clinical_locations-west']])))->toBe([])
        ->and(listingItems(ListingContent::entry('clinical_locations', 'draft', published: false)))->toBe([])
        ->and(listingItems(ListingContent::entry('people', 'gone', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']], false)))->toBe([]);
});

it('lists a provider only at published locations, once each', function (): void {
    ListingContent::collections('pages');
    openClinic();
    ListingContent::entry('clinical_locations', 'draft', published: false);
    ListingContent::entry('pages', 'about');
    $person = ListingContent::entry('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['missing', 'pages-about', 'clinical_locations-draft', 'clinical_locations-west', 'clinical_locations-west'],
    ]);

    expect(codes($person))->toBe(['jane_west']);
});

it('leaves out an unpublished provider at a location', function (): void {
    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']], false);

    expect(codes($clinic))->toBe(['west']);
});

it('lists no provider where the public site is missing', function (): void {
    config()->set('aether-listings-management.content.public_site', 'nowhere');
    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);

    expect(codes($clinic))->toBe(['west']);
});

it('links a provider to the configured site', function (): void {
    config()->set('aether-listings-management.content.public_site', 'doctors');
    config()->set('aether-listings-management.content.production_root', 'https://doctors.example.test');
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'doctors' => ['name' => 'Doctors', 'url' => 'https://doctors.example.test/', 'locale' => 'en_US'],
    ]);
    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $items = listingItems($clinic);

    expect($items[1]->kind)->toBe(Kind::Provider)
        ->and($items[1]->fields['websiteUri'])->toStartWith('https://doctors.example.test/provider/jane');
});

it('reads a name given as text parts and a computed address', function (): void {
    config()->set('aether-listings-management.mapping.location.city', 'resolved_city');
    Collection::computed('clinical_locations', 'resolved_city', static fn (): string => 'Conway');
    Collection::computed('people', 'full_name_with_credentials', static fn (): array => ['text' => 'Jane Doe, MD']);
    Collection::computed('people', 'display_name_short_with_prefix', static fn (): string => 'Dr. Doe');
    $clinic = openClinic(ListingContent::address());
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $items = listingItems($clinic);

    expect($items[0]->fields['storefrontAddress'])->toMatchArray(['locality' => 'Conway'])
        ->and($items[1]->fields['title'])->toContain('Jane Doe, MD');
});

it("reads a child location's parent", function (): void {
    ListingContent::entry('clinical_locations', 'campus', ListingContent::address());
    $child = ListingContent::entry('clinical_locations', 'child');
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The locations are not structured.');
    }

    $tree = $structure->makeTree('default', [['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child']]]]);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The structure has no tree.');
    }

    $tree->save();

    expect(codes($child))->toBe(['campus_child']);
});

it("reads categories as their terms' ids and titles, or as titles alone", function (): void {
    $taxonomy = new Taxonomy;
    $taxonomy->handle('categories');
    $taxonomy->sites(['default']);
    $taxonomy->save();

    $term = new Term;
    $term->taxonomy('categories');
    $term->slug('clinic');
    $term->dataForLocale('default', ['title' => 'Medical clinic', 'gcid' => 'gcid:medical_clinic']);
    $term->save();
    Collection::computed('clinical_locations', 'google_business_profile_categories', static fn (): array => [$term]);
    $clinic = openClinic(['google_business_profile_categories' => ['clinic']]);

    expect(data_get(listingItems($clinic)[0]->fields, 'categories.primaryCategory.name'))->toBe('categories/gcid:medical_clinic');
});

it('falls back to the stored category names where nothing augments', function (): void {
    Collection::computed('clinical_locations', 'google_business_profile_categories', static fn (): array => []);
    $clinic = openClinic(['google_business_profile_categories' => ['Nonsense category']]);

    expect(listingItems($clinic)[0]->unresolvedCategories)->toBe(['Nonsense category']);
});

it('reads photos as the public addresses of their assets', function (): void {
    // Only addresses are read, so the disk needs no files
    config()->set('filesystems.disks.photos', ['driver' => 'local', 'root' => sys_get_temp_dir().'/'.uniqid('photos-', true), 'url' => 'https://cdn.example.test']);
    $container = new AssetContainer;
    $container->handle('photos');
    $container->disk('photos');
    $container->save();

    $asset = new Asset;
    $asset->container($container);
    $asset->path('front.jpg');

    Collection::computed('clinical_locations', 'featured_image', static fn (): array => [$asset, 'not an asset']);
    $clinic = openClinic(['featured_image' => ['front.jpg']]);

    expect(array_map(static fn (Photo $photo): string => $photo->url, listingItems($clinic)[0]->photos))->toBe(['https://cdn.example.test/front.jpg']);
});
