<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\Listings\EntryReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingEntryMatcher;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * Which published entries a Google listing belongs to.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/ListingEntryMatcherTest.php
 */
covers(ListingEntryMatcher::class, EntryReviewListingLookup::class);

beforeEach(function (): void {
    ListingContent::site();
});

/**
 * Google holding listings given as account, name and store code.
 *
 * @param  list<array{string, string, string}>  $rows
 */
function inventory(array $rows): FakeTransport
{
    return ListingContent::google(static function (string $method, string $path, array $query) use ($rows): ?HttpResponse {
        if ($method !== 'GET') {
            return null;
        }

        if ($path === '/v1/accounts') {
            return ListingContent::accounts(...array_values(array_unique(array_column($rows, 0))));
        }

        foreach ($rows as [, $name, $code]) {
            if ($path === '/v1/'.$name) {
                return FakeTransport::json(['name' => $name, 'storeCode' => $code]);
            }
        }

        if (preg_match('~\A/v1/(accounts/\d+)/locations\z~', $path, $match) !== 1) {
            return null;
        }

        $found = array_values(array_filter($rows, static fn (array $row): bool => $row[0] === $match[1] && ($query['filter'] ?? null) === 'storeCode='.json_encode($row[2])));

        return FakeTransport::json(['locations' => array_map(static fn (array $row): array => ['name' => $row[1], 'storeCode' => $row[2]], $found)]);
    });
}

/** @return array{locationEntryId: non-empty-string, providerEntryId: ?string}|null */
function entriesFor(string $location): ?array
{
    return app(ReviewListingLookup::class)->entriesFor($location);
}

it('is the lookup bound where the site binds none', function (): void {
    inventory([]);

    expect(app(ReviewListingLookup::class))->toBeInstanceOf(EntryReviewListingLookup::class);
});

it('matches a clinic, and a provider at each of two clinics', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('clinical_locations', 'east');
    ListingContent::entry('people', 'jane_doe', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west', 'clinical_locations-east']]);
    $rows = [
        ['accounts/101', 'locations/1', 'west'],
        ['accounts/102', 'locations/2', 'jane_doe_west'],
        ['accounts/102', 'locations/3', 'jane_doe_east'],
    ];
    inventory($rows);
    $index = new ListingIndex(array_map(static fn (array $row): array => ['account' => $row[0], 'listing' => ['name' => $row[1], 'storeCode' => $row[2]]], $rows));
    $matcher = app(ListingEntryMatcher::class);
    $east = ['locationEntryId' => 'clinical_locations-east', 'providerEntryId' => 'people-jane_doe'];

    expect(entriesFor('accounts/101/locations/1'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => null])
        ->and(entriesFor('accounts/102/locations/2'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => 'people-jane_doe'])
        ->and(entriesFor('accounts/102/locations/3'))->toBe($east)
        ->and($matcher->match($index, 'accounts/102', 'locations/3', 'jane_doe_east'))->toBe($east)
        // The listing must be the one the inventory holds under the code, in that account
        ->and($matcher->match($index, 'accounts/101', 'locations/3', 'jane_doe_east'))->toBeNull()
        ->and($matcher->match($index, 'accounts/102', 'locations/2', 'jane_doe_east'))->toBeNull()
        ->and($matcher->match(new ListingIndex, 'accounts/102', 'locations/3', 'jane_doe_east'))->toBeNull();
});

it('keeps excluded, unpublished, unrelated and wrong-account listings out', function (): void {
    ListingContent::entry('clinical_locations', 'excluded', ['google_business_profile_exclude_query' => true]);
    ListingContent::entry('clinical_locations', 'no_providers', ['google_business_profile_exclude_providers_query' => true]);
    ListingContent::entry('clinical_locations', 'draft', published: false);
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-no_providers']]);
    ListingContent::entry('people', 'john', ['clinical_locations' => ['clinical_locations-west']]);
    inventory([
        ['accounts/101', 'locations/10', 'excluded'],
        ['accounts/102', 'locations/11', 'jane_no_providers'],
        ['accounts/101', 'locations/12', 'draft'],
        ['accounts/201', 'locations/13', 'west'],
        ['accounts/101', 'locations/14', 'orphan'],
        ['accounts/102', 'locations/15', 'jane_west'],
        ['accounts/102', 'locations/16', 'john_west'],
    ]);
    $log = Log::spy();

    foreach (['101/locations/10', '102/locations/11', '101/locations/12', '201/locations/13', '101/locations/14', '102/locations/15', '102/locations/16', '999/locations/13'] as $path) {
        expect(entriesFor('accounts/'.$path))->toBeNull($path);
    }

    $log->shouldHaveReceived('notice')->with('Skipped a Google listing without one eligible entry match.', ['location' => 'accounts/101/locations/10'])->once();
    $log->shouldHaveReceived('notice')->with('Skipped a review for a listing without one configured account owner.')->once();
});

it("keeps a mobile unit's provider out whatever the providers toggle says", function (): void {
    ListingContent::entry('clinical_locations', 'van', ['location_types' => ['mobile-unit'], 'google_business_profile_exclude_providers_query' => false]);
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-van']]);
    inventory([['accounts/102', 'locations/17', 'jane_van']]);

    expect(entriesFor('accounts/102/locations/17'))->toBeNull();
});

it('refuses a name that is not an account and location, and a listing Google gives no code for', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    $google = inventory([['accounts/101', 'locations/1', ''], ['accounts/101', 'locations/2', 'west']]);
    $log = Log::spy();

    foreach (['x/accounts/101/locations/1', 'accounts/101/locations/1x', 'locations/1'] as $name) {
        expect(entriesFor($name))->toBeNull($name);
    }

    expect($google->requests)->toBe([])
        ->and(entriesFor('accounts/101/locations/1'))->toBeNull();
    $log->shouldHaveReceived('notice')->with('Skipped a Google listing without a confirmed store code.', ['location' => 'accounts/101/locations/1'])->once();
});

it('refuses a duplicate store code in an account outside the configured brands', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    inventory([['accounts/101', 'locations/1', 'west'], ['accounts/999', 'locations/2', 'west']]);

    expect(entriesFor('accounts/101/locations/1'))->toBeNull();
});

it('resolves a location Google delivers twice, and refuses two locations that share a code', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('clinical_locations', 'east');
    inventory([['accounts/101', 'locations/1', 'west'], ['accounts/101', 'locations/1', 'west'], ['accounts/101', 'locations/2', 'east'], ['accounts/101', 'locations/3', 'east']]);

    expect(entriesFor('accounts/101/locations/1'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => null])
        ->and(entriesFor('accounts/101/locations/2'))->toBeNull()
        ->and(entriesFor('accounts/101/locations/3'))->toBeNull();
});

it('uses the parent-prefixed clinic code, inherits exclusion and resolves the brand entry', function (): void {
    ListingContent::entry('organizations', 'partner');
    ListingContent::entry('clinical_locations', 'campus', ['google_business_profile_exclude_query' => true]);
    $branded = ['brand_organization_query' => true, 'brand_organization' => ['organizations-partner']];
    ListingContent::entry('clinical_locations', 'child', $branded);
    ListingContent::entry('clinical_locations', 'partner-clinic', $branded);
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    if (! $structure instanceof CollectionStructure) {
        throw new RuntimeException('The locations are not structured.');
    }

    $tree = $structure->makeTree('default', [
        ['entry' => 'clinical_locations-campus', 'children' => [['entry' => 'clinical_locations-child']]],
        ['entry' => 'clinical_locations-partner-clinic'],
    ]);
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The structure has no tree.');
    }

    $tree->save();
    inventory([['accounts/201', 'locations/20', 'campus_child'], ['accounts/201', 'locations/21', 'partner-clinic']]);

    expect(entriesFor('accounts/201/locations/20'))->toBeNull()
        ->and(entriesFor('accounts/201/locations/21'))->toBe(['locationEntryId' => 'clinical_locations-partner-clinic', 'providerEntryId' => null]);

    $parent = $tree->find('clinical_locations-campus')?->entry();
    if (! $parent instanceof EntryItem) {
        throw new RuntimeException('The parent is not in the tree.');
    }

    $parent->set('google_business_profile_exclude_query', false);
    $parent->saveQuietly();

    expect(entriesFor('accounts/201/locations/20'))->toBe(['locationEntryId' => 'clinical_locations-child', 'providerEntryId' => null]);
});

it('refuses two provider pairs that make the same store code', function (): void {
    ListingContent::entry('clinical_locations', 'west_side');
    ListingContent::entry('clinical_locations', 'side');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west_side']]);
    ListingContent::entry('people', 'jane_west', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-side']]);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/102', 'jane_west_side'))->toBeNull();
});

it('rejects a listing whose account two silos claim, in either order', function (bool $reverse): void {
    $silos = [
        'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/102']],
        'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/101', 'provider' => 'accounts/202']],
    ];
    config()->set('aether-listings-management.silos', $reverse ? array_reverse($silos, true) : $silos);
    ListingContent::entry('clinical_locations', 'west');
    $google = inventory([]);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'west'))->toBeNull()
        ->and(entriesFor('accounts/101/locations/1'))->toBeNull()
        ->and($google->requests)->toBe([]);
})->with([false, true]);

it('reads the collections and the provider field from the configuration', function (): void {
    ListingContent::collections('clinics', 'doctors', 'brands');
    config()->set('aether-listings-management.content', ['locations' => 'clinics', 'providers' => 'doctors', 'organizations' => 'brands', 'provider_locations' => 'works_at']);
    ListingContent::entry('brands', 'partner');
    ListingContent::entry('clinics', 'west', ['brand_organization_query' => true, 'brand_organization' => ['brands-partner']]);
    ListingContent::entry('doctors', 'jane', ['clinical_role_query' => true, 'works_at' => ['clinics-west']]);
    $matcher = app(ListingEntryMatcher::class);

    expect($matcher->matchContent('accounts/201', 'west'))->toBe(['locationEntryId' => 'clinics-west', 'providerEntryId' => null])
        ->and($matcher->matchContent('accounts/202', 'jane_west'))->toBe(['locationEntryId' => 'clinics-west', 'providerEntryId' => 'doctors-jane']);
});

it('keeps out a provider whose entry is excluded', function (): void {
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west'], 'google_business_profile_clinical_exclude_query' => true]);

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/102', 'jane_west'))->toBeNull();
});

it('goes past the locations that do not claim the code', function (bool $branded): void {
    ListingContent::entry('organizations', 'partner');
    // Read first: it is another brand's, or its own code is shorter
    ListingContent::entry('clinical_locations', 'a', $branded ? ['brand_organization_query' => true, 'brand_organization' => ['organizations-partner']] : []);
    ListingContent::entry('clinical_locations', 'z_a');

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'z_a'))->toBe(['locationEntryId' => 'clinical_locations-z_a', 'providerEntryId' => null]);
})->with([true, false]);

it('says no more about a listing Google gives no store code for', function (): void {
    $google = inventory([['accounts/101', 'locations/1', '']]);
    $log = Log::spy();

    expect(entriesFor('accounts/101/locations/1'))->toBeNull()
        ->and(ListingContent::sent($google, 'GET', '/v1/accounts'))->toBe([]);
    $log->shouldHaveReceived('notice')->once();
});

it('takes no entry of another collection for a location', function (): void {
    ListingContent::collections('pages');
    ListingContent::entry('clinical_locations', 'west');
    ListingContent::entry('pages', 'west');

    expect(app(ListingEntryMatcher::class)->matchContent('accounts/101', 'west'))->toBe(['locationEntryId' => 'clinical_locations-west', 'providerEntryId' => null]);
});

it('matches a listing that carries an ID code, and syncs the entry under that code', function (): void {
    $location = str_repeat('l', 30);
    $person = str_repeat('p', 40);
    $source = static fn (int $post): array => ['site' => 'uamshealth.com', 'id' => $post, 'type' => 'post'];
    ListingContent::entry('clinical_locations', $location, ['wordpress_source' => $source(1051275)]);
    $provider = ListingContent::entry('people', $person, ['clinical_role_query' => true, 'wordpress_source' => $source(1039557), 'clinical_locations' => ['clinical_locations-'.$location]]);
    inventory([['accounts/102', 'locations/1', 'id--p1039557-l1051275']]);

    expect(entriesFor('accounts/102/locations/1'))->toBe(['locationEntryId' => 'clinical_locations-'.$location, 'providerEntryId' => 'people-'.$person]);

    // The sync of the saved provider asks for the listing under the same code
    $items = app(ListingSyncEntries::class)->items($provider);

    expect(array_map(static fn (SyncItem $item): string => $item->storeCode, $items))->toBe(['id--p1039557-l1051275']);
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
