<?php

declare(strict_types=1);

use Statamic\Assets\Asset;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site;
use Statamic\Fields\Value;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Photo;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingSyncTestCase;

uses(ListingSyncTestCase::class);

covers(ListingSyncEntries::class);

beforeEach(function (): void {
    foreach (['clinical_locations', 'people', 'misc'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default']);
        $collection->save();
    }
    config()->set([
        'aether-listings-management.silos' => [
            'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
        ],
        'aether-listings-management.mapping.tracking' => [],
    ]);
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => 'https://uamshealth.com/', 'locale' => 'en_US'],
    ]);
});

/** @param array<string, mixed> $fields */
function saveEntryForSync(Entry $entry, string $collection, string $slug, array $fields = [], bool $published = true): Entry
{
    $entry->collection($collection);
    $entry->id($collection.'-'.$slug);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published($published);
    $entry->data(['title' => $slug] + $fields);
    $entry->saveQuietly();

    return $entry;
}

final class EntryWithListingFields extends Entry
{
    /** @param array<string, Value|null> $listingFields */
    public function __construct(private readonly array $listingFields)
    {
        parent::__construct();
    }

    #[Override]
    public function augmentedValue(mixed $key): mixed
    {
        return is_string($key) && array_key_exists($key, $this->listingFields)
            ? $this->listingFields[$key]
            : parent::augmentedValue($key);
    }
}

it('uses a resolved address and keeps array field mappings for attributes and biographies', function (): void {
    config()->set([
        'aether-listings-management.mapping.location.street' => 'resolved_street_address',
        'aether-listings-management.mapping.location.city' => 'city',
        'aether-listings-management.mapping.location.state' => 'state',
        'aether-listings-management.mapping.location.postal_code' => 'postal',
        'aether-listings-management.mapping.provider.name' => 'provider_heading',
        'aether-listings-management.mapping.provider.short_name' => 'provider_short',
    ]);
    $mapping = config()->array('aether-listings-management.mapping.location');
    $mapping[] = 'spare';
    $mapping['facility'] = '';
    config()->set('aether-listings-management.mapping.location', $mapping);
    $clinic = new class extends Entry
    {
        #[Override]
        public function get(mixed $key, mixed $fallback = null): mixed
        {
            if ($key === '') {
                throw new RuntimeException('An empty field handle should not be read.');
            }

            return parent::get($key, $fallback);
        }

        #[Override]
        public function value(mixed $key): mixed
        {
            return $key === 'resolved_street_address' ? '10 Resolved Rd' : parent::value($key);
        }
    };
    saveEntryForSync($clinic, 'clinical_locations', 'west', [
        'resolved_street_address' => 'Outdated address',
        'city' => 'Little Rock',
        'state' => 'AR',
        'postal' => '72201',
        'google_business_profile_has_wheelchair_accessible_entrance' => true,
    ]);
    $provider = saveEntryForSync(new Entry, 'people', 'jane', [
        'clinical_locations' => ['clinical_locations-west'],
        'provider_heading' => ['text' => 'Jane Doe'],
        'provider_short' => ['text' => 'Dr. Doe'],
        'spare' => 'Not a listing field',
        'bio_clinical' => 'The full provider biography.',
    ]);
    $entries = app(ListingSyncEntries::class);
    $location = $entries->items($clinic)[0];
    $person = $entries->items($provider)[0];

    expect($location->fields['storefrontAddress'])->toMatchArray(['addressLines' => ['10 Resolved Rd']])
        ->and($location->attributes)->toBe(['has_wheelchair_accessible_entrance' => true])
        ->and($person->fields['title'])->toContain('Jane Doe')
        ->and($person->fields['profile'])->toBe(['description' => 'The full provider biography.']);
});

it('inherits listing details from the immediate parent of a child clinic', function (): void {
    $locations = Collection::findByHandle('clinical_locations');
    if ($locations === null) {
        throw new RuntimeException('The locations collection must exist.');
    }
    $locations->structureContents(['root' => false]);
    $locations->save();

    saveEntryForSync(new Entry, 'clinical_locations', 'campus', ['short_desc' => 'Campus description.']);
    saveEntryForSync(new Entry, 'clinical_locations', 'building', ['short_desc' => 'Building description.']);
    $clinic = saveEntryForSync(new Entry, 'clinical_locations', 'clinic', ['short_desc' => 'Clinic description.']);
    $structure = $locations->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The clinic structure must exist.');
    }
    $tree = $structure->makeTree('default', [[
        'entry' => 'clinical_locations-campus',
        'children' => [[
            'entry' => 'clinical_locations-building',
            'children' => [['entry' => 'clinical_locations-clinic']],
        ]],
    ]]);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The clinic tree must exist.');
    }
    $tree->save();

    $listing = app(ListingSyncEntries::class)->items($clinic)[0];
    expect($listing->storeCode)->toBe('building_clinic')
        ->and($listing->fields['profile'])->toBe(['description' => 'Building description.']);
});

it('maps valid asset URLs and actual category IDs from augmented listing fields', function (): void {
    $primary = new LocalizedTerm(new Term, 'default');
    $primary->set('gcid', 'medical_clinic');
    $primary->set('title', 'Clinic');

    $termWithLocale = Mockery::mock(Term::class);
    $termWithLocale->shouldReceive('inDefaultLocale')->andReturn($primary);
    $additional = new LocalizedTerm(new Term, 'default');
    $additional->set('gcid', 'hospital');
    $additional->set('title', 'Hospital');

    $unmapped = new LocalizedTerm(new Term, 'default');
    $unmapped->set('title', 'Unknown category');

    $asset = Mockery::mock(Asset::class);
    $asset->shouldReceive('absoluteUrl')->andReturn('https://example.test/clinic.jpg');
    $noUrl = Mockery::mock(Asset::class);
    $noUrl->shouldReceive('absoluteUrl')->andReturn(null);
    $gallery = Mockery::mock(Asset::class);
    $gallery->shouldReceive('absoluteUrl')->andReturn('https://example.test/gallery.jpg');
    $sign = Mockery::mock(Asset::class);
    $sign->shouldReceive('absoluteUrl')->andReturn('https://example.test/sign.jpg');

    $clinic = new EntryWithListingFields([
        'featured_image' => new Value(collect([$asset, 'file-name-only.jpg', $noUrl])),
        'gallery_image' => new Value(collect([$noUrl, $gallery])),
        'wayfinding_image' => new Value($sign),
        'google_business_profile_categories' => new Value(collect([$termWithLocale, $additional, $unmapped])),
    ]);
    saveEntryForSync($clinic, 'clinical_locations', 'west', [
        'featured_image' => ['site::clinic.jpg'],
        'gallery_image' => ['site::gallery.jpg'],
        'wayfinding_image' => ['site::sign.jpg'],
        'google_business_profile_categories' => ['clinic', 'hospital', 'unmapped'],
    ]);
    saveEntryForSync(new Entry, 'people', 'jane', ['clinical_locations' => ['clinical_locations-west']]);

    [$listing, $provider] = app(ListingSyncEntries::class)->items($clinic);
    expect(Photo::urls($listing->photos))->toBe(['https://example.test/clinic.jpg', 'https://example.test/gallery.jpg'])
        ->and(Photo::urls($provider->photos))->toBe(['https://example.test/sign.jpg'])
        ->and($listing->fields['categories'])->toBe([
            'primaryCategory' => ['name' => 'categories/gcid:medical_clinic'],
            'additionalCategories' => [['name' => 'categories/gcid:hospital']],
        ])
        ->and($listing->unresolvedCategories)->toBe(['Unknown category']);
});

it('keeps stale category labels for review when no term can be resolved', function (?Value $augmented): void {
    $clinic = new EntryWithListingFields(['google_business_profile_categories' => $augmented]);
    saveEntryForSync($clinic, 'clinical_locations', 'west', ['google_business_profile_categories' => ['Old category']]);

    expect(app(ListingSyncEntries::class)->items($clinic)[0]->unresolvedCategories)->toBe(['Old category']);
})->with([
    'missing augmentation' => [null],
    'empty augmented collection' => [new Value(collect())],
]);

it('only prepares eligible published location relationships for a provider', function (): void {
    saveEntryForSync(new Entry, 'clinical_locations', 'west');
    $draft = saveEntryForSync(new Entry, 'clinical_locations', 'draft', published: false);
    saveEntryForSync(new Entry, 'misc', 'about');
    $provider = saveEntryForSync(new Entry, 'people', 'jane', [
        'clinical_locations' => ['clinical_locations-draft', 'misc-about', 'missing', 'clinical_locations-west', 'clinical_locations-west', 9],
    ]);
    Entries::partialMock()->shouldNotReceive('find')->with(9);
    $entries = app(ListingSyncEntries::class);

    expect($entries->items($draft))->toBe([])
        ->and(array_column($entries->items($provider), 'storeCode'))->toBe(['jane_west']);
});

it('does not read mapping fields for drafts or unrelated collections', function (): void {
    $entry = new class extends Entry
    {
        #[Override]
        public function get(mixed $key, mixed $fallback = null): mixed
        {
            if ($key === 'clinical_locations' || $key === 'brand_organization') {
                throw new RuntimeException('Entry fields were read before checking whether the entry can sync.');
            }

            return parent::get($key, $fallback);
        }
    };
    $entry->locale('default');
    $entry->collection('clinical_locations');
    $entry->published(false);

    $entries = app(ListingSyncEntries::class);
    expect($entries->items($entry))->toBe([]);

    $entry->collection('misc');
    $entry->published(true);

    expect($entries->items($entry))->toBe([]);
});

it('asks the repository for published providers related to the saved clinic only', function (): void {
    $clinic = saveEntryForSync(new Entry, 'clinical_locations', 'west', [
        'google_business_profile_exclude_query' => true,
    ]);
    $incomplete = new Entry;
    $incomplete->collection('people');
    $incomplete->id('people-incomplete');
    $incomplete->slug('');
    $incomplete->set('clinical_locations', ['clinical_locations-west']);

    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('where')->once()->with('collection', 'people');
    $query->shouldReceive('whereStatus')->once()->with('published');
    $query->shouldReceive('whereJsonContains')->once()->with('clinical_locations', 'clinical_locations-west');
    $query->shouldReceive('get')->once()->andReturn(collect(['a malformed row', $incomplete]));
    Entries::partialMock()->shouldReceive('query')->once()->andReturn($query);

    expect(app(ListingSyncEntries::class)->items($clinic))->toBe([]);
});

it('keeps provider work as a list when a clinic excludes only its own listing', function (): void {
    $clinic = saveEntryForSync(new Entry, 'clinical_locations', 'west', [
        'google_business_profile_exclude_query' => true,
    ]);
    saveEntryForSync(new Entry, 'people', 'jane', ['clinical_locations' => ['clinical_locations-west']]);
    $items = app(ListingSyncEntries::class)->items($clinic);

    expect(array_keys($items))->toBe([0])
        ->and(array_column($items, 'storeCode'))->toBe(['jane_west']);
});

it('keeps the clinic listing when the public provider site is missing', function (): void {
    config()->set('aether-listings-management.listing_sync.public_site', 'missing');
    $clinic = saveEntryForSync(new Entry, 'clinical_locations', 'west');
    $provider = saveEntryForSync(new Entry, 'people', 'jane', ['clinical_locations' => ['clinical_locations-west']]);
    $entries = app(ListingSyncEntries::class);

    expect(array_column($entries->items($clinic), 'storeCode'))->toBe(['west'])
        ->and($entries->items($provider))->toBe([]);
});

it('does not prepare a location that has not been saved with an identifier', function (): void {
    $clinic = new Entry;
    $clinic->collection('clinical_locations');
    $clinic->locale('default');
    $clinic->slug('west');
    $clinic->published(true);

    expect(app(ListingSyncEntries::class)->items($clinic))->toBe([]);
});
