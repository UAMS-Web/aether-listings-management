<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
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
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EveryProviderQualifies;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\TemporaryPaths;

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
 * Put the locations in a tree, as the Control Panel's structure does.
 *
 * @param  list<array<string, mixed>>  $branches  The tree's branches, each an entry id and its children.
 */
function locationTree(array $branches): void
{
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The locations are not structured.');
    }

    $tree = $structure->makeTree('default', $branches);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The structure has no tree.');
    }

    $tree->save();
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

it("syncs a parent location's child locations, at any depth, and the providers at them", function (): void {
    $campus = ListingContent::entry('clinical_locations', 'campus', ListingContent::address());
    ListingContent::entry('clinical_locations', 'child');
    ListingContent::entry('clinical_locations', 'grandchild');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-child']] + ListingContent::personName());
    locationTree([['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child', 'children' => [['entry' => 'clinical_locations-grandchild']]]]]]);

    expect(codes($campus))->toBe(['campus', 'campus_child', 'jane_child', 'child_grandchild']);
});

it('leaves out a child location that is not published', function (): void {
    $campus = ListingContent::entry('clinical_locations', 'campus', ListingContent::address());
    ListingContent::entry('clinical_locations', 'child', published: false);
    ListingContent::entry('clinical_locations', 'live');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-child']] + ListingContent::personName());
    locationTree([['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child'], ['entry' => 'clinical_locations-live']]]]);

    expect(codes($campus))->toBe(['campus', 'campus_live']);
});

it('lists only its own for a location in a collection with no structure', function (): void {
    $collection = Collection::make('clinical_locations');
    $collection->sites(['default']);
    $collection->save();

    $campus = ListingContent::entry('clinical_locations', 'campus', ListingContent::address());

    expect(codes($campus))->toBe(['campus']);
});

it("does not add the parent's listings to a child's", function (): void {
    ListingContent::entry('clinical_locations', 'campus', ListingContent::address());
    $child = ListingContent::entry('clinical_locations', 'child');
    locationTree([['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child']]]]);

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
    config()->set('filesystems.disks.photos', ['driver' => 'local', 'root' => TemporaryPaths::make('photos'), 'url' => 'https://cdn.example.test']);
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

/** Run the public site at an address that is not its production one. */
function awayFromProduction(): void
{
    config()->set('aether-listings-management.content.production_root', 'https://elsewhere.example.test');
}

it('asks only for the published providers listed at the location', function (): void {
    ListingContent::collections('pages');
    awayFromProduction();
    $clinic = openClinic();
    $at = static fn (string $location): array => ['clinical_role_query' => true, 'clinical_locations' => [$location]];
    ListingContent::entry('people', 'jane', $at('clinical_locations-west'));
    ListingContent::entry('people', 'gone', $at('clinical_locations-west'), false);
    ListingContent::entry('people', 'away', $at('clinical_locations-east'));
    ListingContent::entry('people', '', $at('clinical_locations-west'));
    ListingContent::entry('pages', 'about', $at('clinical_locations-west'));
    $draft = ListingContent::entry('clinical_locations', 'draft', published: false);
    ListingContent::entry('people', 'early', $at('clinical_locations-draft'));
    $log = Log::spy();

    expect(codes($clinic))->toBe(['west']);
    // A draft location and a page ask for nothing at all
    listingItems($draft);
    listingItems(ListingContent::entry('pages', 'other', $at('clinical_locations-west')));

    $log->shouldHaveReceived('warning')->with('Provider listing sync needs the public site at its production address.', ['entry' => 'people-jane'])->once();
    $log->shouldHaveReceived('warning')->once();
});

it('lists providers from a site away from its production address on a dry run', function (): void {
    config()->set('aether-listings-management.modes', ['uams' => 'dry-run']);
    awayFromProduction();
    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);

    expect(codes($clinic))->toBe(['west', 'jane_west']);
});

it('builds one address whether or not the site adds trailing slashes', function (string $root): void {
    config()->set('aether-listings-management.content.production_root', $root);
    URL::enforceTrailingSlashes();

    try {
        $clinic = openClinic();
        ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
        $items = listingItems($clinic);
    } finally {
        URL::enforceTrailingSlashes(false);
    }

    expect($items)->toHaveCount(2)
        ->and($items[1]->fields['websiteUri'])->toStartWith('https://uamshealth.com/provider/jane');
})->with(['https://uamshealth.com', 'https://uamshealth.com/']);

it('lists no provider on a dry run where the public site is missing', function (): void {
    config()->set('aether-listings-management.modes', ['uams' => 'dry-run']);
    config()->set('aether-listings-management.content.public_site', 'nowhere');

    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);

    expect(codes($clinic))->toBe(['west']);
});

it('keeps the providers of an excluded location in a plain list', function (): void {
    $clinic = openClinic(['google_business_profile_exclude_query' => true]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);

    expect(array_keys(listingItems($clinic)))->toBe([0])
        ->and(codes($clinic))->toBe(['jane_west']);
});

it('ignores a location reference that is not an id', function (): void {
    openClinic();
    $person = ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => [['nested'], 'clinical_locations-west']]);

    expect(codes($person))->toBe(['jane_west']);
});

it('lists nothing at a location whose brand has no silo', function (): void {
    ListingContent::entry('organizations', 'nobody');
    $clinic = openClinic(['brand_organization_query' => true, 'brand_organization' => ['organizations-nobody']]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);

    expect(listingItems($clinic))->toBe([]);
});

it("puts a branded location in its brand's silo", function (): void {
    ListingContent::entry('organizations', 'partner');
    $clinic = openClinic(['brand_organization_query' => true, 'brand_organization' => ['organizations-partner']]);

    expect(array_column(listingItems($clinic), 'silo'))->toBe(['partner']);
});

it('does not read special hours for a field the mapping leaves blank', function (): void {
    config()->set('aether-listings-management.mapping.location.special_hours', '');
    $source = new class implements SpecialHoursSource
    {
        public int $calls = 0;

        public function rowsFor(EntryItem $location, mixed $rows): mixed
        {
            $this->calls++;

            return [];
        }
    };
    app()->instance(SpecialHoursSource::class, $source);

    listingItems(openClinic());

    expect($source->calls)->toBe(0);
});

it('reads a mapping entry given without a role', function (): void {
    config()->set('aether-listings-management.mapping.location.0', 'street');

    expect(codes(openClinic(ListingContent::address())))->toBe(['west']);
});

it('reads a computed short name', function (): void {
    Collection::computed('people', 'display_name_short_with_prefix', static fn (): array => ['text' => 'Dr. Computed']);
    $clinic = openClinic();
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']] + ListingContent::personName());

    expect(json_encode(listingItems($clinic)[1]->fields, JSON_THROW_ON_ERROR))->toContain('Dr. Computed is a health care provider');
});

it('reads the cover, the other photos and the wayfinding photo from their assets', function (): void {
    config()->set('filesystems.disks.photos', ['driver' => 'local', 'root' => TemporaryPaths::make('photos'), 'url' => 'https://cdn.example.test']);
    $container = new AssetContainer;
    $container->handle('photos');
    $container->disk('photos');
    $container->save();
    foreach (['featured_image' => 'cover.jpg', 'gallery_image' => 'other.jpg', 'wayfinding_image' => 'way.jpg'] as $field => $path) {
        $asset = new Asset;
        $asset->container($container);
        $asset->path($path);
        Collection::computed('clinical_locations', $field, static fn (): array => [$asset]);
    }

    $clinic = openClinic(['featured_image' => ['cover.jpg'], 'gallery_image' => ['other.jpg'], 'wayfinding_image' => ['way.jpg']]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west']]);
    $urls = array_map(static fn (SyncItem $item): array => array_map(static fn (Photo $photo): string => $photo->url, $item->photos), listingItems($clinic));

    expect($urls)->toBe([
        ['https://cdn.example.test/cover.jpg', 'https://cdn.example.test/other.jpg'],
        ['https://cdn.example.test/way.jpg'],
    ]);
});

it('keeps the category id and the title of each term', function (): void {
    $taxonomy = new Taxonomy;
    $taxonomy->handle('categories');
    $taxonomy->sites(['default']);
    $taxonomy->save();

    $terms = [];

    foreach (['by-id' => ['title' => 'Unknown title', 'gcid' => 'gcid:medical_clinic'], 'by-title' => ['title' => 'No such category']] as $slug => $data) {
        $term = new Term;
        $term->taxonomy('categories');
        $term->slug($slug);
        $term->dataForLocale('default', $data);
        $term->save();
        $terms[] = $term;
    }

    Collection::computed('clinical_locations', 'google_business_profile_categories', static fn (): array => $terms);
    $item = listingItems(openClinic(['google_business_profile_categories' => ['by-id', 'by-title']]))[0];

    expect(data_get($item->fields, 'categories.primaryCategory.name'))->toBe('categories/gcid:medical_clinic')
        ->and($item->unresolvedCategories)->toBe(['No such category']);
});

it("keeps a draft copy of an imported entry from taking over its original's ID code", function (): void {
    $source = static fn (int $post): array => ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => $post, 'type' => 'post']];
    $long = str_repeat('l', 65);
    $original = ListingContent::entry('clinical_locations', $long, $source(123));
    $copy = ListingContent::entry('clinical_locations', $long.'-1', $source(123), published: false);
    $alone = ListingContent::entry('clinical_locations', str_repeat('m', 65), $source(456), published: false);
    $entries = app(ListingSyncEntries::class);

    expect(array_keys($entries->rows($original)))->toBe(['id--l123'])
        ->and($entries->rows($copy))->toBe([])
        // An unpublished entry no published one shares a code with is still traced
        ->and(array_keys($entries->rows($alone)))->toBe(['id--l456']);
});

it('traces a draft location of no silo under its ID code', function (): void {
    $draft = ListingContent::entry('clinical_locations', str_repeat('n', 65), [
        'brand_organization_query' => true,
        'wordpress_source' => ['site' => 'uamshealth.com', 'id' => 789, 'type' => 'post'],
    ], published: false);

    $rows = app(ListingSyncEntries::class)->rows($draft);

    expect(array_keys($rows))->toBe(['id--l789'])
        ->and($rows['id--l789']['silo'])->toBeNull();
});

it('still traces a draft entry whose slug code a published entry also makes', function (): void {
    $parent = ListingContent::entry('clinical_locations', 'main');
    $child = ListingContent::entry('clinical_locations', 'west');
    locationTree([['entry' => $parent->id(), 'children' => [['entry' => $child->id()]]]]);
    $draft = ListingContent::entry('clinical_locations', 'main_west', published: false);

    expect(array_keys(app(ListingSyncEntries::class)->rows($draft)))->toBe(['main_west']);
});

it('sends two published entries that claim one ID code to review, naming both', function (): void {
    $source = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 123, 'type' => 'post']];
    $long = str_repeat('l', 65);
    $original = ListingContent::entry('clinical_locations', $long, $source);
    $copy = ListingContent::entry('clinical_locations', $long.'-1', $source);

    foreach ([$original, $copy] as $entry) {
        $items = listingItems($entry);
        $location = collect($items)->firstWhere('storeCode', 'id--l123');
        $reason = $location instanceof SyncItem ? (string) $location->reviewReason : '';

        expect($location)->toBeInstanceOf(SyncItem::class)
            ->and($reason)->toContain('Store code id--l123 is claimed by 2 published entries')
            ->and($reason)->toContain('clinical_locations/'.$long.' '.Values::str($original->id()))
            ->and($reason)->toContain('clinical_locations/'.$long.'-1 '.Values::str($copy->id()))
            ->and($reason)->toContain('Clear the wordpress_source field on the copy');
    }
});

it('syncs a single entry of an ID code as before, and a copy that is unpublished leaves it alone', function (): void {
    $source = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 456, 'type' => 'post']];
    $long = str_repeat('m', 65);
    $original = ListingContent::entry('clinical_locations', $long, $source);
    ListingContent::entry('clinical_locations', $long.'-1', $source, published: false);

    $items = listingItems($original);

    expect(array_column($items, 'storeCode'))->toContain('id--l456')
        ->and(collect($items)->firstWhere('storeCode', 'id--l456')?->reviewReason)->toBeNull();
});

it('reports no conflict for two published entries whose slug codes differ', function (): void {
    $one = ListingContent::entry('clinical_locations', 'east');
    ListingContent::entry('clinical_locations', 'west');

    expect(collect(listingItems($one))->pluck('reviewReason')->filter()->all())->toBe([]);
});

it('words the review reason with the count and each claimant in order, for a location', function (): void {
    $source = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 321, 'type' => 'post']];
    $long = str_repeat('k', 65);
    $original = ListingContent::entry('clinical_locations', $long, $source);
    $copy = ListingContent::entry('clinical_locations', $long.'-1', $source);

    $location = collect(listingItems($original))->firstWhere('storeCode', 'id--l321');

    expect($location?->reviewReason)->toBe('Store code id--l321 is claimed by 2 published entries (clinical_locations/'.$long.' '.Values::str($original->id()).', clinical_locations/'.$long.'-1 '.Values::str($copy->id()).'), so the listing is not synced. Clear the wordpress_source field on the copy, or unpublish it');
});

it('names the provider and the location of each claimant of a provider code', function (): void {
    $place = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 900, 'type' => 'post']];
    $person = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 800, 'type' => 'post']];
    $location = ListingContent::entry('clinical_locations', str_repeat('q', 40), $place);
    $fields = ['clinical_role_query' => true, 'clinical_locations' => [Values::str($location->id())]];
    $jane = ListingContent::entry('people', str_repeat('j', 40), $person + $fields);
    $copy = ListingContent::entry('people', str_repeat('j', 40).'-1', $person + $fields);

    $provider = collect(listingItems($location))->firstWhere('storeCode', 'id--p800-l900');
    $reason = $provider instanceof SyncItem ? (string) $provider->reviewReason : '';

    expect($reason)->toContain('people/'.str_repeat('j', 40).' '.Values::str($jane->id()).' at clinical_locations/'.str_repeat('q', 40).' '.Values::str($location->id()))
        ->and($reason)->toContain('people/'.str_repeat('j', 40).'-1 '.Values::str($copy->id()).' at clinical_locations/');
});

it('reports no conflict for an unpublished copy, whose code one published entry holds', function (): void {
    $source = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 654, 'type' => 'post']];
    $long = str_repeat('o', 65);
    ListingContent::entry('clinical_locations', $long, $source);
    $copy = ListingContent::entry('clinical_locations', $long.'-1', $source, published: false);

    expect(collect(listingItems($copy))->pluck('reviewReason')->filter()->all())->toBe([]);
});

it('reports no conflict for an excluded location whose ID code two entries claim', function (): void {
    $source = ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 987, 'type' => 'post'], 'google_business_profile_exclude_query' => true];
    $long = str_repeat('e', 65);
    $original = ListingContent::entry('clinical_locations', $long, $source);
    ListingContent::entry('clinical_locations', $long.'-1', $source);

    expect(collect(listingItems($original))->pluck('reviewReason')->filter()->all())->toBe([]);
});

it('leaves out, with no review, a provider of an ID code whom the site does not list', function (): void {
    $location = ListingContent::entry('clinical_locations', str_repeat('r', 40), ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 910, 'type' => 'post']]);
    ListingContent::entry('people', str_repeat('s', 40), [
        'wordpress_source' => ['site' => 'uamshealth.com', 'id' => 810, 'type' => 'post'],
        'clinical_role_query' => false,
        'clinical_locations' => [Values::str($location->id())],
    ]);

    $codes = array_column(listingItems($location), 'storeCode');

    expect($codes)->toBe([str_repeat('r', 40)])
        ->and(collect(listingItems($location))->pluck('reviewReason')->filter()->all())->toBe([]);
});

it('leaves out, with no review, an ID code whose account two silos claim', function (): void {
    config()->set('aether-listings-management.silos', [
        'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
        'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/202']],
    ]);
    $location = ListingContent::entry('clinical_locations', str_repeat('u', 65), ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 911, 'type' => 'post']]);

    expect(listingItems($location))->toBe([]);
});
