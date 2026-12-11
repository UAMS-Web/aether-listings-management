<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as Entries;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\SiteReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingSyncTestCase;

uses(ListingSyncTestCase::class);

covers(ListingEntryMatcher::class, SiteReviewListingLookup::class);

beforeEach(function (): void {
    foreach (['clinical_locations', 'people', 'organizations'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default']);
        if ($handle === 'clinical_locations') {
            $collection->structureContents(['root' => false]);
        }

        $collection->save();
    }
    config()->set([
        'aether-listings-management.silos' => [
            'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
            'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/201', 'provider' => 'accounts/202']],
        ],
    ]);
    app()->instance(ProviderEligibility::class, new class implements ProviderEligibility
    {
        public function qualifies(EntryItem $provider): bool
        {
            return $provider->get('clinical_role_query') === true;
        }
    });
});

/** @param array<string, mixed> $fields */
function saveListingMatchEntry(string $collection, string $slug, array $fields = [], bool $published = true): void
{
    $entry = new EntryItem;
    $entry->collection($collection);
    $entry->id($collection.'-'.$slug);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published($published);
    $entry->data(['title' => $slug] + $fields);
    $entry->saveQuietly();
}

/**
 * @param  list<string>  $slugs
 * @param  list<EntryItem|string>  $rows
 */
function listingMatchQuery(string $collection, array $slugs, array $rows): MockInterface
{
    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('where')->once()->with('collection', $collection);
    $query->shouldReceive('whereIn')->once()->with('slug', $slugs);
    $query->shouldReceive('whereStatus')->once()->with('published');
    $query->shouldReceive('get')->once()->andReturn(collect($rows));

    return $query;
}

function listingMatchRow(string $collection, string $slug, ?string $id): EntryItem
{
    $entry = new class extends EntryItem
    {
        #[Override]
        public function parent(): null
        {
            return null;
        }
    };
    $entry->collection($collection);
    $entry->slug($slug);
    $entry->id($id);

    return $entry;
}

it('ignores a blank or invalid field mapping and does not look up an absent brand reference', function (): void {
    config()->set('aether-listings-management.mapping.location', [
        'exclude' => '',
        'exclude_providers' => ['invalid'],
        'brand_query' => 'has_brand',
        'brand' => '',
    ]);
    $location = listingMatchRow('clinical_locations', 'west', 'location-west');
    $location->set('has_brand', true);
    Entries::partialMock()->shouldNotReceive('find');

    expect(app(ListingEntryMatcher::class)->locationData($location)->values)->toBe(['has_brand' => true]);

    config()->set('aether-listings-management.mapping.location.brand', 'organization');
    expect(app(ListingEntryMatcher::class)->locationData($location)->values)->toBe([
        'has_brand' => true, 'organization' => null,
    ]);
});

it('queries only viable slug splits and continues past invalid rows and suffix-only clinic matches', function (): void {
    $wrong = listingMatchRow('clinical_locations', 'west', 'location-west');
    $missingId = listingMatchRow('clinical_locations', 'jane_west', null);
    $emptyId = listingMatchRow('clinical_locations', 'jane_west', '');
    $valid = listingMatchRow('clinical_locations', 'jane_west', 'location-jane-west');
    $locations = listingMatchQuery('clinical_locations', ['jane_west', 'west'], ['invalid row', $missingId, $wrong, $emptyId, $valid]);
    $providers = listingMatchQuery('people', ['jane'], []);
    Entries::partialMock()->shouldReceive('query')->twice()->andReturn($locations, $providers);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'jane_west'))->toBe([
        'locationEntryId' => 'location-jane-west', 'providerEntryId' => null,
    ]);
});

it('does not query providers when a store code has no provider split', function (): void {
    $west = listingMatchRow('clinical_locations', 'west', 'location-west');
    $locations = listingMatchQuery('clinical_locations', ['west'], [$west]);
    Entries::partialMock()->shouldReceive('query')->once()->andReturn($locations);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'west'))->toBe([
        'locationEntryId' => 'location-west', 'providerEntryId' => null,
    ]);
});

it('uses the default eligibility rule and ignores candidate providers without an identifier', function (): void {
    app()->forgetInstance(ProviderEligibility::class);
    $west = listingMatchRow('clinical_locations', 'west', 'location-west');
    $noId = listingMatchRow('people', 'jane', null);
    $emptyId = listingMatchRow('people', 'jane', '');
    $valid = listingMatchRow('people', 'jane', 'provider-jane');
    foreach ([$noId, $emptyId, $valid] as $person) {
        $person->set('clinical_locations', ['location-west']);
    }
    $locations = listingMatchQuery('clinical_locations', ['jane_west', 'west'], [$west]);
    $providers = listingMatchQuery('people', ['jane'], [$noId, $emptyId, $valid]);
    Entries::partialMock()->shouldReceive('query')->twice()->andReturn($locations, $providers);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/102', 'jane_west'))->toBe([
        'locationEntryId' => 'location-west', 'providerEntryId' => 'provider-jane',
    ]);
});

/**
 * @param  list<array{account: string, listing: array{name: string, storeCode: string}}>  $listings
 */
function fakeGoogleListingInventory(array $listings): void
{
    Http::preventStrayRequests();
    Http::fake(static function (Request $request) use ($listings) {
        expect($request->method())->toBe(str_starts_with($request->url(), 'https://oauth2.googleapis.com/') ? 'POST' : 'GET');
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/token') {
            return Http::response(['access_token' => 'fixture-token', 'expires_in' => 3600]);
        }

        if ($path === '/v1/accounts') {
            return Http::response(['accounts' => array_map(
                static fn (string $account): array => ['name' => $account, 'accountName' => 'Clinic group for '.$account, 'type' => 'LOCATION_GROUP'],
                array_values(array_unique(array_column($listings, 'account'))),
            )]);
        }

        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        expect($query['readMask'] ?? null)->toBe('name,storeCode');

        if (\is_string($path)) {
            foreach ($listings as $row) {
                if ($path === '/v1/'.$row['listing']['name']) {
                    return Http::response($row['listing']);
                }
            }

            if (preg_match('~\A/v1/(accounts/\d+)/locations\z~', $path, $matches) === 1) {
                expect($query['filter'] ?? null)->toBeString()->toStartWith('storeCode="');
                $matchesForAccount = array_filter($listings, static fn (array $record): bool => $record['account'] === $matches[1]
                    && $query['filter'] === 'storeCode='.json_encode($record['listing']['storeCode'], JSON_THROW_ON_ERROR));

                return Http::response(['locations' => array_column($matchesForAccount, 'listing')]);
            }
        }

        throw new RuntimeException('Unexpected Google request in the listing test.');
    });
}

it('connects the review lookup to the same match for a clinic and a provider at two clinics', function (): void {
    saveListingMatchEntry('clinical_locations', 'west');
    saveListingMatchEntry('clinical_locations', 'east');
    saveListingMatchEntry('people', 'jane_doe', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west', 'clinical_locations-east'],
    ]);
    $records = [
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/1', 'storeCode' => 'west']],
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/2', 'storeCode' => 'jane_doe_west']],
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/3', 'storeCode' => 'jane_doe_east']],
    ];
    fakeGoogleListingInventory($records);
    $log = Log::spy();
    $lookup = app(ReviewListingLookup::class);
    $inventory = new ListingIndex($records);

    expect($lookup->entriesFor('accounts/101/locations/1'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => null])
        ->and($lookup->entriesFor('accounts/102/locations/2'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-jane_doe'])
        ->and($lookup->entriesFor('accounts/102/locations/3'))->toBe(app(ListingEntryMatcher::class)->match($inventory, 'accounts/102', 'locations/3', 'jane_doe_east'))
        ->toBe(['locationEntryId' => 'clinical_locations-east', 'providerEntryId' => 'people-jane_doe']);
    $log->shouldNotHaveReceived('notice');
});

it('keeps excluded, unpublished, unrelated and wrong-account listings out of review intake', function (): void {
    saveListingMatchEntry('clinical_locations', 'excluded', ['google_business_profile_exclude_query' => true]);
    saveListingMatchEntry('clinical_locations', 'no_providers', ['google_business_profile_exclude_providers_query' => true]);
    saveListingMatchEntry('clinical_locations', 'draft', published: false);
    saveListingMatchEntry('clinical_locations', 'west');
    saveListingMatchEntry('people', 'jane', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-no_providers'],
    ]);
    fakeGoogleListingInventory([
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/10', 'storeCode' => 'excluded']],
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/11', 'storeCode' => 'jane_no_providers']],
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/12', 'storeCode' => 'draft']],
        ['account' => 'accounts/201', 'listing' => ['name' => 'locations/13', 'storeCode' => 'west']],
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/14', 'storeCode' => 'orphan']],
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/15', 'storeCode' => 'jane_west']],
    ]);
    $lookup = app(ReviewListingLookup::class);

    foreach (['101/locations/10', '102/locations/11', '101/locations/12', '201/locations/13', '101/locations/14', '102/locations/15'] as $path) {
        expect($lookup->entriesFor('accounts/'.$path))->toBeNull();
    }

    expect($lookup->entriesFor('accounts/999/locations/13'))->toBeNull();
});

it('refuses a duplicate store code even when the other Google account is outside the configured brands', function (): void {
    saveListingMatchEntry('clinical_locations', 'west');
    fakeGoogleListingInventory([
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/1', 'storeCode' => 'west']],
        ['account' => 'accounts/999', 'listing' => ['name' => 'locations/2', 'storeCode' => 'west']],
    ]);

    $log = Log::spy();
    expect(app(ReviewListingLookup::class)->entriesFor('accounts/101/locations/1'))->toBeNull();
    $log->shouldHaveReceived('notice')->once()->with('Skipped a Google listing without one eligible entry match.', [
        'location' => 'accounts/101/locations/1',
    ]);
});

it('refuses to attach a review when Google does not confirm the listing identity', function (array $identity): void {
    saveListingMatchEntry('clinical_locations', 'west');
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fixture-token', 'expires_in' => 3600]),
        'https://mybusinessbusinessinformation.googleapis.com/v1/locations/1?*' => Http::response($identity),
    ]);

    $log = Log::spy();
    expect(app(ReviewListingLookup::class)->entriesFor('accounts/101/locations/1'))->toBeNull();
    Http::assertSentCount(2);
    $log->shouldHaveReceived('notice')->once()->with('Skipped a Google listing without a confirmed store code.', [
        'location' => 'accounts/101/locations/1',
    ]);
})->with([
    'missing store code' => [['name' => 'locations/1']],
    'wrong listing name' => [['name' => 'locations/2', 'storeCode' => 'west']],
]);

it('refuses a review with an invalid resource name before asking Google', function (): void {
    Http::fake([]);
    $log = Log::spy();

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/101/locations/west'))->toBeNull();
    Http::assertNothingSent();
    $log->shouldHaveReceived('notice')->once()->with('Skipped a review for a listing without one configured account owner.');
});

it('does not attach a review to another listing with the same code after its original listing goes missing', function (): void {
    saveListingMatchEntry('clinical_locations', 'west');
    $inventory = new ListingIndex([
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/2', 'storeCode' => 'west']],
    ]);

    expect(app(ListingEntryMatcher::class)->match($inventory, 'accounts/101', 'locations/1', 'west'))->toBeNull();
});

it('does not match a normally eligible provider barred by the host or by the provider entry', function (): void {
    saveListingMatchEntry('clinical_locations', 'west');
    saveListingMatchEntry('people', 'allowed', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
    ]);
    saveListingMatchEntry('people', 'barred', [
        'clinical_locations' => ['clinical_locations-west'],
    ]);
    saveListingMatchEntry('people', 'declined', [
        'clinical_role_query' => true,
        'clinical_locations' => ['clinical_locations-west'],
        'google_business_profile_clinical_exclude_query' => true,
    ]);
    $matcher = app(ListingEntryMatcher::class);
    expect($matcher->matchContent('accounts/102', 'allowed_west'))
        ->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-allowed'])
        ->and($matcher->matchContent('accounts/102', 'barred_west'))->toBeNull()
        ->and($matcher->matchContent('accounts/102', 'declined_west'))->toBeNull();
});

it('uses the parent-prefixed clinic code, inherits exclusion and resolves the brand entry', function (): void {
    saveListingMatchEntry('organizations', 'partner');
    saveListingMatchEntry('clinical_locations', 'campus', ['google_business_profile_exclude_query' => true]);
    saveListingMatchEntry('clinical_locations', 'child', [
        'brand_organization_query' => true,
        'brand_organization' => ['organizations-partner'],
    ]);
    saveListingMatchEntry('clinical_locations', 'partner-clinic', [
        'brand_organization_query' => true,
        'brand_organization' => ['organizations-partner'],
    ]);

    $structure = Collection::findByHandle('clinical_locations')?->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The clinical location tree is missing.');
    }

    $tree = $structure->makeTree('default', [
        ['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child']]],
        ['entry' => 'clinical_locations-partner-clinic'],
    ]);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The clinical location tree did not initialize.');
    }

    $tree->save();

    $child = $tree->find('clinical_locations-child')?->entry();
    if (! $child instanceof EntryItem) {
        throw new RuntimeException('The child clinic is missing.');
    }
    $identity = app(ListingEntryMatcher::class)->locationData($child);
    expect($identity->title)->toBe('')
        ->and($identity->parent?->slug)->toBe('campus')
        ->and($identity->parent?->title)->toBe('');

    fakeGoogleListingInventory([
        ['account' => 'accounts/201', 'listing' => ['name' => 'locations/20', 'storeCode' => 'campus_child']],
        ['account' => 'accounts/201', 'listing' => ['name' => 'locations/21', 'storeCode' => 'partner-clinic']],
    ]);
    $lookup = app(ReviewListingLookup::class);
    expect($lookup->entriesFor('accounts/201/locations/20'))->toBeNull()
        ->and($lookup->entriesFor('accounts/201/locations/21'))->toBe(['locationEntryId' => 'clinical_locations-partner-clinic', 'providerEntryId' => null]);

    $parent = $tree->find('clinical_locations-campus')?->entry();
    if (! $parent instanceof EntryItem) {
        throw new RuntimeException('The parent clinic is missing.');
    }

    $parent->set('google_business_profile_exclude_query', false);
    $parent->saveQuietly();

    expect($lookup->entriesFor('accounts/201/locations/20'))->toBe(['locationEntryId' => 'clinical_locations-child', 'providerEntryId' => null]);
});

it('refuses two published provider pairs that generate the same store code', function (): void {
    saveListingMatchEntry('clinical_locations', 'west_side');
    saveListingMatchEntry('clinical_locations', 'side');
    saveListingMatchEntry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west_side']]);
    saveListingMatchEntry('people', 'jane_west', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-side']]);
    fakeGoogleListingInventory([['account' => 'accounts/102', 'listing' => ['name' => 'locations/30', 'storeCode' => 'jane_west_side']]]);

    expect(app(ReviewListingLookup::class)->entriesFor('accounts/102/locations/30'))->toBeNull();
});

it('keeps a parent-prefixed store code with its own brand when a different brand has the same slug', function (): void {
    saveListingMatchEntry('organizations', 'partner');
    saveListingMatchEntry('clinical_locations', 'campus_west', [
        'brand_organization_query' => true,
        'brand_organization' => 'organizations-partner',
    ]);
    saveListingMatchEntry('clinical_locations', 'campus');
    saveListingMatchEntry('clinical_locations', 'west');
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The clinical location tree is missing.');
    }
    $tree = $structure->makeTree('default', [
        ['entry' => 'clinical_locations-campus_west'],
        ['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-west']]],
    ]);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The clinical location tree did not initialize.');
    }
    $tree->save();

    $matcher = app(ListingEntryMatcher::class);
    expect($matcher->matchContent('accounts/101', 'campus_west'))
        ->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => null])
        ->and($matcher->matchContent('accounts/201', 'campus_west'))
        ->toBe(['locationEntryId' => 'clinical_locations-campus_west', 'providerEntryId' => null]);
});

it('rejects a listing when two silos claim its group in either configuration order', function (bool $reverse): void {
    $configuration = [
        'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
        'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/202']],
    ];
    config()->set('aether-listings-management.silos', $reverse ? array_reverse($configuration, true) : $configuration);
    saveListingMatchEntry('clinical_locations', 'west');
    Http::preventStrayRequests();
    Http::fake();

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'west'))->toBeNull()
        ->and(app(ReviewListingLookup::class)->entriesFor('accounts/101/locations/1'))->toBeNull();
    Http::assertNothingSent();
})->with([false, true]);
