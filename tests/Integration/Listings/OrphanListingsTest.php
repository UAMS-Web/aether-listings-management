<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\HttpResponse;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingCloser;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncStep;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The listings no published entry stands behind: reported with the days left, closed after 14, and never deleted.
 *
 * @command  vendor/bin/pest tests/Integration/Listings/OrphanListingsTest.php
 */
covers(OrphanListings::class, ListingCloser::class, ListingSyncEntries::class, ListingSyncRunner::class, ServiceProvider::class);

const DAY = 86400;

beforeEach(function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ListingContent::address());
    ListingContent::entry('clinical_locations', 'east', ListingContent::address());
    ListingContent::entry('people', 'jane', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-west', 'clinical_locations-east']] + ListingContent::personName());
});

/** An entry the test saved. */
function orphanEntry(string $id): EntryItem
{
    $entry = Entry::find($id);

    return $entry instanceof EntryItem ? $entry : throw new RuntimeException($id.' is not saved.');
}

function orphanJane(): EntryItem
{
    return orphanEntry('people-jane');
}

function orphanWest(): EntryItem
{
    return orphanEntry('clinical_locations-west');
}

function orphanPublish(EntryItem $entry, bool $published): void
{
    $entry->published($published);
    $entry->saveQuietly();
}

/** @param  list<mixed>  $locations */
function orphanPlace(EntryItem $entry, array $locations): void
{
    $entry->set('clinical_locations', $locations);
    $entry->saveQuietly();
}

function orphanRename(EntryItem $entry, string $slug): void
{
    $entry->slug($slug);
    $entry->saveQuietly();
}

/**
 * Put locations in a tree, as the Control Panel's structure does.
 *
 * @param  list<array<string, mixed>>  $branches
 */
function orphanTree(array $branches): void
{
    $structure = Collection::findByHandle('clinical_locations')?->structure();
    $tree = $structure instanceof CollectionStructure ? $structure->makeTree('default', $branches) : null;
    if (! $tree instanceof CollectionTree) {
        throw new RuntimeException('The locations are not structured.');
    }

    $tree->save();
}

/**
 * Google as the closing sees it: the account groups, one URL attribute and one true or false attribute.
 *
 * @param  int  $status  The status of a write to a listing.
 */
function orphanGoogle(int $status = 200): FakeTransport
{
    // The client is kept for the life of the process, with the transport it was made with
    app()->forgetInstance(Client::class);

    return ListingContent::google(static function (string $method, string $path) use ($status): ?HttpResponse {
        if ($path === '/v1/accounts') {
            return ListingContent::accounts('accounts/101', 'accounts/102');
        }

        if (str_ends_with($path, '/attributes')) {
            return $method === 'GET'
                ? FakeTransport::json(['attributes' => [
                    ['name' => 'attributes/url_appointment', 'valueType' => 'URL', 'values' => [['uriValue' => 'https://example.test']]],
                    ['name' => 'attributes/has_wifi', 'valueType' => 'BOOL', 'values' => [true]],
                ]])
                : FakeTransport::json([]);
        }

        return preg_match('~\A/v1/locations/[0-9]+\z~', $path) === 1 && $method === 'PATCH' ? FakeTransport::json([], $status) : null;
    });
}

/**
 * The listings Google shows for the content: each location's, and each provider's at both.
 *
 * @param  array<string, string>  $statuses  Store code => the status of the listing, where it is not open.
 */
function orphanShown(array $statuses = []): ListingIndex
{
    $listing = static fn (int $id, string $code, string $account): array => ['account' => $account, 'listing' => ['name' => 'locations/'.$id, 'storeCode' => $code, 'openInfo' => ['status' => $statuses[$code] ?? 'OPEN']]];

    return new ListingIndex([
        $listing(1, 'west', 'accounts/101'),
        $listing(2, 'east', 'accounts/101'),
        $listing(3, 'jane_west', 'accounts/102'),
        $listing(4, 'jane_east', 'accounts/102'),
    ]);
}

/** Keep where the listings of the content come from, as every sync run does. */
function orphanRegister(EntryItem ...$entries): void
{
    foreach ($entries as $entry) {
        app(OrphanRecords::class)->remember(app(ListingSyncEntries::class)->rows($entry));
    }
}

/**
 * @param  list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}>  $report
 * @return array<string, array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}> The report by store code.
 */
function orphansByCode(array $report): array
{
    return array_column($report, null, 'store_code');
}

/**
 * @param  list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}>  $report
 * @return list<SyncStep>
 */
function orphanCloseDue(int $now, array $report, ListingIndex $index, ?Silos $silos = null): array
{
    return app(OrphanListings::class)->close($now, $report, $index, $silos ?? app(Silos::class), new ListingCloser(app(Client::class)), app(ActivityLog::class));
}

/**
 * @param  list<SyncStep>  $steps
 * @return list<string> Each step's store code and action.
 */
function orphanActions(array $steps): array
{
    return array_map(static fn (SyncStep $step): string => $step->item->storeCode.' '.$step->action()->value, $steps);
}

/**
 * @param  list<SyncStep>  $steps
 * @return list<string> Each step's reason.
 */
function orphanReasons(array $steps): array
{
    return array_map(static fn (SyncStep $step): string => $step->reason(), $steps);
}

it("reports an unpublished provider's listings with the cause and the days left", function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);

    $report = orphansByCode(app(OrphanListings::class)->check(1000, orphanShown()));

    expect(array_keys($report))->toBe(['jane_west', 'jane_east'])
        ->and($report['jane_west'])->toBe(['store_code' => 'jane_west', 'silo' => 'uams', 'kind' => 'provider', 'cause' => 'unpublished', 'since' => 1000, 'days_left' => 14, 'closed' => null])
        ->and(orphansByCode(app(OrphanListings::class)->check(1000 + 5 * DAY + 60, orphanShown()))['jane_east']['days_left'])->toBe(9)
        ->and(app(OrphanRecords::class)->orphans()['jane_east']['since'])->toBe(1000);
});

it('closes both listings of an unpublished provider after 14 continuous days, and deletes nothing', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    // On the thirteenth day nothing is due
    expect(orphanCloseDue(1000 + 13 * DAY, $orphans->check(1000 + 13 * DAY, orphanShown()), orphanShown()))->toBe([])
        ->and($google->writes())->toBe([]);

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());
    $patch = json_decode(Values::str(ListingContent::sent($google, 'PATCH', '/v1/locations/3')[0]['body']), true);

    expect(orphanActions($steps))->toBe(['jane_west close', 'jane_east close'])
        ->and(orphanReasons($steps))->toBe(['Closed after 14 days: unpublished', 'Closed after 14 days: unpublished'])
        ->and($patch)->toBe([
            'openInfo' => ['status' => 'CLOSED_PERMANENTLY'],
            'websiteUri' => '',
            'profile' => ['description' => ''],
            'phoneNumbers' => ['primaryPhone' => '', 'additionalPhones' => []],
            'labels' => [],
            'categories' => ['additionalCategories' => []],
        ])
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/3')[0]['url'])->toContain('updateMask='.rawurlencode(ListingCloser::MASK))
        // Only the URL attribute is cleared
        ->and(json_decode(Values::str(ListingContent::sent($google, 'PATCH', '/v1/locations/3/attributes')[0]['body']), true))->toBe(['name' => 'locations/3/attributes', 'attributes' => [['name' => 'attributes/url_appointment', 'values' => []]]])
        ->and(array_values(array_unique(array_column($google->writes(), 'method'))))->toBe(['PATCH'])
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBe(1000 + 14 * DAY)
        ->and(array_column(app(ActivityLog::class)->recent(), 'action'))->toBe(['close', 'close'])
        ->and(app(ActivityLog::class)->recent()[0])->toMatchArray(['store_code' => 'jane_east', 'silo' => 'uams', 'mode' => 'live', 'entry' => 'people-jane']);

    // A second pass closes nothing again
    $written = count($google->writes());

    expect(orphanCloseDue(1000 + 15 * DAY, $orphans->check(1000 + 15 * DAY, orphanShown()), orphanShown()))->toBe([])
        ->and($google->writes())->toHaveCount($written);
});

it('closes nothing for an entry set to draft and published again, and restarts the period on the next unpublishing', function (): void {
    orphanRegister(orphanJane());
    $orphans = app(OrphanListings::class);
    orphanPublish(orphanJane(), false);
    $orphans->check(1000, orphanShown());
    orphanPublish(orphanJane(), true);
    $google = orphanGoogle();

    expect($orphans->check(1000 + 13 * DAY, orphanShown()))->toBe([])
        ->and(app(OrphanRecords::class)->orphans())->toBe([])
        ->and(orphanCloseDue(1000 + 20 * DAY, [], orphanShown()))->toBe([])
        ->and($google->writes())->toBe([]);

    orphanPublish(orphanJane(), false);

    expect(orphansByCode($orphans->check(1000 + 14 * DAY, orphanShown()))['jane_west']['days_left'])->toBe(14);
});

it('reports and closes the listings of a deleted entry, which no longer exists', function (): void {
    orphanRegister(orphanJane());
    orphanJane()->delete();
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);

    expect(orphansByCode($orphans->check(1000, orphanShown()))['jane_east']['cause'])->toBe('deleted');

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());

    expect(orphanReasons($steps))->toBe(['Closed after 14 days: deleted', 'Closed after 14 days: deleted'])
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/4'))->toHaveCount(1);
});

it('reports the listings of a location that is unpublished, and the providers there', function (): void {
    orphanRegister(orphanWest(), orphanJane());
    orphanPublish(orphanWest(), false);

    $report = orphansByCode(app(OrphanListings::class)->check(1000, orphanShown()));

    expect(array_keys($report))->toBe(['west', 'jane_west'])
        ->and(array_column($report, 'cause'))->toBe(['unpublished', 'unpublished']);
});

it('reports a listing of a deleted location', function (): void {
    orphanRegister(orphanWest());
    orphanWest()->delete();

    expect(array_column(app(OrphanListings::class)->check(1000, orphanShown()), 'cause'))->toBe(['deleted', 'deleted']);
});

it('reports only the listing of a location a provider was removed from, and closes that one', function (): void {
    orphanRegister(orphanJane());
    orphanPlace(orphanJane(), ['clinical_locations-west']);
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);
    $report = orphansByCode($orphans->check(1000, orphanShown()));

    expect($report)->toHaveKey('jane_east')->not->toHaveKey('jane_west')
        ->and($report['jane_east']['cause'])->toBe('association removed');

    orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());

    expect(ListingContent::sent($google, 'PATCH', '/v1/locations/4'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/3'))->toBe([]);
});

it('restores the association on day 13 and closes nothing', function (): void {
    orphanRegister(orphanJane());
    orphanPlace(orphanJane(), ['clinical_locations-west']);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());
    orphanPlace(orphanJane(), ['clinical_locations-west', 'clinical_locations-east']);

    expect($orphans->check(1000 + 13 * DAY, orphanShown()))->toBe([]);
});

it('reports a slug change and never closes it', function (): void {
    orphanRegister(orphanJane());
    orphanRename(orphanJane(), 'janet');
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $report = $orphans->check(1000 + 30 * DAY, orphanShown());

    expect(array_column($report, 'cause'))->toBe(['slug changed', 'slug changed'])
        ->and(orphanCloseDue(1000 + 30 * DAY, $report, orphanShown()))->toBe([])
        ->and($google->writes())->toBe([]);
});

it('reads a slug change of the parent too', function (): void {
    $child = ListingContent::entry('clinical_locations', 'child');
    orphanTree([['entry' => 'clinical_locations-west', 'children' => [['entry' => 'clinical_locations-child']]]]);
    orphanRegister($child);
    orphanRename(orphanWest(), 'westward');
    $index = new ListingIndex([['account' => 'accounts/101', 'listing' => ['name' => 'locations/9', 'storeCode' => 'west_child']]]);

    expect(array_column(app(OrphanListings::class)->check(1000, $index), 'cause'))->toBe(['slug changed']);
});

it('starts the period at the first check for an entry already unpublished, though the sync never saw it', function (): void {
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);

    $report = orphansByCode($orphans->check(1000, orphanShown()));

    expect(array_keys($report))->toBe(['jane_west', 'jane_east'])
        ->and($report['jane_west'])->toMatchArray(['cause' => 'unpublished', 'since' => 1000, 'days_left' => 14]);
});

it('takes up nothing Google does not show', function (): void {
    orphanPublish(orphanJane(), false);

    expect(app(OrphanListings::class)->check(1000, new ListingIndex([])))->toBe([])
        ->and(app(OrphanRecords::class)->listings())->toBe([]);
});

it('takes up the listings of an unpublished location and its providers', function (): void {
    orphanPublish(orphanWest(), false);

    expect(array_keys(orphansByCode(app(OrphanListings::class)->check(1000, orphanShown()))))->toBe(['west', 'jane_west']);
});

it('forgets a listing Google no longer shows', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    expect($orphans->check(1000 + DAY, new ListingIndex([])))->toBe([])
        ->and(app(OrphanRecords::class)->listings())->toBe([])
        ->and(app(OrphanRecords::class)->orphans())->toBe([]);
});

it('logs the planned closure of a dry run and writes nothing', function (): void {
    config()->set('aether-listings-management.modes.uams', 'dry-run');
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());

    expect(orphanReasons($steps))->toBe(['Dry run, no write made: unpublished for 14 days', 'Dry run, no write made: unpublished for 14 days'])
        ->and($google->writes())->toBe([])
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBeNull()
        ->and(app(ActivityLog::class)->recent()[0])->toMatchArray(['action' => 'close', 'mode' => 'dry-run']);
});

it('says why a planned closure is capped, ahead of its cause', function (): void {
    config()->set('aether-listings-management.production_host', 'other.example.test');
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());
    $reason = 'Dry run, no write made (the host in APP_URL is not the one in BUSINESS_PROFILE_PRODUCTION_HOST): unpublished for 14 days';

    expect(orphanReasons($steps))->toBe([$reason, $reason]);
});

it('leaves a listing of a silo that is off alone', function (): void {
    config()->set('aether-listings-management.modes.uams', 'off');
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);

    expect(orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000, orphanShown()), orphanShown()))->toBe([])
        ->and(orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown()))->toBe([])
        ->and($google->writes())->toBe([]);
});

it('marks a listing already closed on Google without writing', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $google = orphanGoogle();
    $orphans = app(OrphanListings::class);
    $index = orphanShown(['jane_west' => 'CLOSED_PERMANENTLY']);
    $orphans->check(1000, $index);

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, $index), $index);

    expect(orphanReasons($steps))->toBe(['Already closed on Google', 'Closed after 14 days: unpublished'])
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBe(1000 + 14 * DAY)
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/3'))->toBe([]);
});

it('holds a listing for review where two carry its store code', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $google = orphanGoogle();
    $index = new ListingIndex([
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/3', 'storeCode' => 'jane_west']],
        ['account' => 'accounts/101', 'listing' => ['name' => 'locations/8', 'storeCode' => 'jane_west']],
        ['account' => 'accounts/102', 'listing' => ['name' => 'locations/4', 'storeCode' => 'jane_east']],
    ]);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, $index);

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, $index), $index);

    expect(orphanActions($steps))->toBe(['jane_west review', 'jane_east close'])
        ->and(orphanReasons($steps)[0])->toBe('Closing needs review: 2 listings carry this store code')
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/3'))->toBe([])
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBeNull();
});

it('logs a failed closure and goes on, and stops at a rate limit', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());
    orphanGoogle(403);

    $steps = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());

    expect(orphanActions($steps))->toBe(['jane_west error', 'jane_east error'])
        ->and(app(OrphanRecords::class)->orphans()['jane_west']['closed'])->toBeNull();

    orphanGoogle(429);

    expect(static fn (): array => orphanCloseDue(1000 + 15 * DAY, $orphans->check(1000 + 15 * DAY, orphanShown()), orphanShown()))->toThrow(RateLimitedException::class)
        ->and(array_column(app(ActivityLog::class)->recent(), 'action'))->toHaveCount(3);
});

it('keeps a closed listing in the report once its entry is published again, for a person to reopen', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());
    orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown());
    orphanPublish(orphanJane(), true);

    $report = orphansByCode($orphans->check(1000 + 20 * DAY, orphanShown()));

    expect($report['jane_west'])->toMatchArray(['cause' => 'republished', 'closed' => 1000 + 14 * DAY])
        ->and(orphanCloseDue(1000 + 40 * DAY, array_values($report), orphanShown()))->toBe([]);

    // Unpublished again, the listing stays closed and the period starts over
    orphanPublish(orphanJane(), false);

    expect(orphansByCode($orphans->check(1000 + 30 * DAY, orphanShown()))['jane_west'])->toMatchArray(['cause' => 'unpublished', 'since' => 1000 + 30 * DAY, 'closed' => 1000 + 14 * DAY]);
});

it('holds the period when the cause changes', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    orphanJane()->delete();

    expect(orphansByCode($orphans->check(1000 + 5 * DAY, orphanShown()))['jane_west'])->toMatchArray(['cause' => 'deleted', 'since' => 1000, 'days_left' => 9]);
});

it('gives each listing the entry that stands behind it, and the slugs its store code is made from', function (): void {
    $entries = app(ListingSyncEntries::class);

    expect($entries->rows(orphanJane()))->toBe([
        'jane_west' => ['kind' => 'provider', 'silo' => 'uams', 'location' => 'clinical_locations-west', 'provider' => 'people-jane', 'slugs' => ['west', '', 'jane']],
        'jane_east' => ['kind' => 'provider', 'silo' => 'uams', 'location' => 'clinical_locations-east', 'provider' => 'people-jane', 'slugs' => ['east', '', 'jane']],
    ])
        ->and($entries->rows(orphanWest()))->toBe([
            'west' => ['kind' => 'location', 'silo' => 'uams', 'location' => 'clinical_locations-west', 'provider' => null, 'slugs' => ['west', '', '']],
            'jane_west' => ['kind' => 'provider', 'silo' => 'uams', 'location' => 'clinical_locations-west', 'provider' => 'people-jane', 'slugs' => ['west', '', 'jane']],
        ])
        ->and($entries->rows(ListingContent::entry('organizations', 'brand')))->toBe([]);
});

it('gives the rows of a location its child locations and their providers, and none of a child when it is unpublished', function (): void {
    ListingContent::entry('clinical_locations', 'child');
    ListingContent::entry('people', 'sam', ['clinical_role_query' => true, 'clinical_locations' => ['clinical_locations-child']] + ListingContent::personName());
    orphanTree([['entry' => 'clinical_locations-west', 'children' => [['entry' => 'clinical_locations-child']]]]);
    $entries = app(ListingSyncEntries::class);

    expect(array_keys($entries->rows(orphanWest())))->toBe(['west', 'jane_west', 'west_child', 'sam_child'])
        ->and($entries->rows(orphanWest())['west_child']['slugs'])->toBe(['child', 'west', ''])
        ->and(array_keys($entries->rows(orphanEntry('clinical_locations-child'))))->toBe(['west_child', 'sam_child']);

    orphanPublish(orphanWest(), false);

    expect(array_keys($entries->rows(orphanWest())))->toBe(['west', 'jane_west']);
});

it('lists the entries that are not published, in both collections', function (): void {
    $draft = ListingContent::entry('clinical_locations', 'draft', published: false);
    $other = ListingContent::entry('people', 'draft', published: false);

    expect(array_map(static fn (EntryItem $entry): string => Values::str($entry->id()), app(ListingSyncEntries::class)->unpublished()))->toBe([Values::str($draft->id()), Values::str($other->id())]);
});

it('keeps where a sync run found each listing', function (): void {
    ListingContent::listings(['accounts/101' => [], 'accounts/102' => []]);
    Artisan::call('statamic:listings-management:sync', ['entries' => ['clinical_locations-west']]);

    expect(array_keys(app(OrphanRecords::class)->listings()))->toBe(['west', 'jane_west']);
});

it('does not fail a sync run over listing sources it cannot keep', function (): void {
    ListingContent::listings(['accounts/101' => [], 'accounts/102' => []]);
    app()->instance(OrphanRecords::class, new class implements OrphanRecords
    {
        public function listings(): array
        {
            return [];
        }

        public function remember(array $rows): void
        {
            throw new RuntimeException('disk full');
        }

        public function orphans(): array
        {
            return [];
        }

        public function record(array $orphans): void {}

        public function forget(string $storeCode): void {}

        public function readable(): bool
        {
            return true;
        }
    });
    $log = Log::spy();

    $status = Artisan::call('statamic:listings-management:sync', ['entries' => ['clinical_locations-west']]);

    expect($status)->toBe(0);
    $log->shouldHaveReceived('error')->with('Listing sources could not be kept.', ['error' => 'disk full'])->once();
});

it('counts a day only once it has fully passed, and sorts the oldest first', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    expect(orphansByCode($orphans->check(1000 + DAY - 1, orphanShown()))['jane_west']['days_left'])->toBe(14)
        ->and(orphansByCode($orphans->check(1000 + DAY, orphanShown()))['jane_west']['days_left'])->toBe(13)
        ->and(orphansByCode($orphans->check(1000 + 14 * DAY - 1, orphanShown()))['jane_west']['days_left'])->toBe(1)
        ->and(orphansByCode($orphans->check(1000 + 40 * DAY, orphanShown()))['jane_west']['days_left'])->toBe(0);

    // The older orphan comes first whatever order they were recorded in
    app(OrphanRecords::class)->record([
        'jane_east' => ['cause' => 'unpublished', 'since' => 500, 'closed' => null],
        'jane_west' => ['cause' => 'unpublished', 'since' => 100, 'closed' => null],
    ]);

    expect(array_column($orphans->report(1000), 'store_code'))->toBe(['jane_west', 'jane_east']);
});

it('skips a listing already closed, left alone or off, and still reaches the one that is due', function (): void {
    config()->set('aether-listings-management.modes.partner', 'off');
    orphanRegister(orphanJane());
    app(OrphanRecords::class)->remember(['far' => ['kind' => 'location', 'silo' => 'partner', 'location' => 'clinical_locations-west', 'provider' => null, 'slugs' => ['far', '', '']]]);
    $google = orphanGoogle();
    app(OrphanRecords::class)->record(['jane_east' => ['cause' => 'unpublished', 'since' => 0, 'closed' => null]]);
    $row = static fn (string $code, ?string $silo, string $cause, ?int $closed, int $left = 0): array => ['store_code' => $code, 'silo' => $silo, 'kind' => 'provider', 'cause' => $cause, 'since' => 0, 'days_left' => $left, 'closed' => $closed];
    $report = [
        $row('jane_west', 'uams', 'unpublished', 5),
        $row('jane_west', 'uams', 'slug changed', null),
        $row('jane_west', 'uams', 'republished', null),
        $row('jane_west', 'uams', 'unpublished', null, 1),
        $row('far', 'partner', 'unpublished', null),
        $row('jane_east', 'uams', 'unpublished', null),
    ];

    $steps = orphanCloseDue(20 * DAY, $report, orphanShown());

    expect(orphanActions($steps))->toBe(['jane_east close'])
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/4'))->toHaveCount(1)
        ->and(ListingContent::sent($google, 'PATCH', '/v1/locations/3'))->toBe([]);
});

it('records what a closure was, and that nothing waits or is held', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    orphanGoogle();
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $step = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, orphanShown()), orphanShown())[0];

    expect($step->waiting)->toBeFalse()
        ->and($step->held)->toBeNull()
        ->and($step->outcome?->written)->toBeTrue()
        ->and($step->outcome?->retryable)->toBeFalse()
        ->and($step->outcome?->attributes)->toBe(['url_appointment'])
        ->and($step->outcome?->listingName)->toBe('locations/3');
});

it('records a dry run, a review and a failure as steps that wait for nothing', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $report = $orphans->check(1000 + 14 * DAY, orphanShown());

    config()->set('aether-listings-management.modes.uams', 'dry-run');
    $dry = orphanCloseDue(1000 + 14 * DAY, $report, orphanShown())[0];

    config()->set('aether-listings-management.modes.uams', 'live');
    $unnamed = new ListingIndex([['account' => 'accounts/102', 'listing' => ['storeCode' => 'jane_west']]]);
    $review = orphanCloseDue(1000 + 14 * DAY, $report, $unnamed)[0];

    orphanGoogle(403);
    $error = orphanCloseDue(1000 + 14 * DAY, $report, orphanShown())[0];

    expect([$dry->waiting, $dry->held, $dry->outcome?->written, $dry->outcome?->listingName])->toBe([false, null, false, 'locations/3'])
        ->and([$review->waiting, $review->held, $review->outcome])->toBe([false, 'Closing needs review: 1 listings carry this store code', null])
        ->and(orphanReasons([$review]))->toBe(['Closing needs review: 1 listings carry this store code'])
        ->and([$error->waiting, $error->held, $error->outcome?->retryable, $error->outcome?->written, $error->outcome?->listingName])->toBe([false, null, false, false, 'locations/3']);
});

it('stops a run on a rate limit as a refusal, after logging the step', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, orphanShown());

    $report = $orphans->check(1000 + 14 * DAY, orphanShown());
    orphanGoogle(429);

    try {
        orphanCloseDue(1000 + 14 * DAY, $report, orphanShown());
        $thrown = null;
    } catch (RateLimitedException $rateLimitedException) {
        $thrown = $rateLimitedException;
    }

    expect($thrown?->refused)->toBeTrue()
        ->and(app(ActivityLog::class)->recent())->toHaveCount(1)
        ->and(app(ActivityLog::class)->recent()[0])->toMatchArray(['action' => 'error']);
});

it('keeps a provider whose locations repeat or include something that is no id', function (): void {
    orphanPlace(orphanJane(), ['clinical_locations-west', 'clinical_locations-west']);

    expect(array_keys(app(ListingSyncEntries::class)->rows(orphanJane())))->toBe(['jane_west']);

    orphanPlace(orphanJane(), [5, 'clinical_locations-east']);

    expect(array_keys(app(ListingSyncEntries::class)->rows(orphanJane())))->toBe(['jane_east']);
});

it('leaves a provider without a row, and without a warning, where the site is not at its production address', function (): void {
    config()->set('aether-listings-management.content.production_root', 'https://elsewhere.example.test');
    $log = Log::spy();

    expect(app(ListingSyncEntries::class)->rows(orphanJane()))->toBe([])
        ->and(app(ListingSyncEntries::class)->rows(orphanWest()))->toHaveKey('west');
    $log->shouldNotHaveReceived('warning');
});

it('skips a recorded orphan whose listing source is unknown and still reports the rest', function (): void {
    orphanRegister(orphanJane());
    app(OrphanRecords::class)->record([
        'unknown' => ['cause' => 'deleted', 'since' => 1, 'closed' => null],
        'jane_west' => ['cause' => 'unpublished', 'since' => 2, 'closed' => null],
    ]);

    expect(array_column(app(OrphanListings::class)->report(1000), 'store_code'))->toBe(['jane_west']);
});

it('marks a listing already closed on Google as a step that waits for nothing', function (): void {
    orphanRegister(orphanJane());
    orphanPublish(orphanJane(), false);
    $index = orphanShown(['jane_west' => 'CLOSED_PERMANENTLY']);
    $orphans = app(OrphanListings::class);
    $orphans->check(1000, $index);

    $step = orphanCloseDue(1000 + 14 * DAY, $orphans->check(1000 + 14 * DAY, $index), $index)[0];

    expect([$step->waiting, $step->held, $step->outcome?->written, $step->outcome?->listingName])->toBe([false, null, false, 'locations/3']);
});

it('reads the provider locations field from the configured content settings', function (): void {
    config()->set('aether-listings-management.content.provider_locations', 'sites');
    $jane = orphanJane();
    $jane->set('sites', ['clinical_locations-west', 'clinical_locations-east']);
    $jane->saveQuietly();
    orphanRegister(orphanJane());
    $jane = orphanJane();
    $jane->set('sites', ['clinical_locations-west']);
    $jane->saveQuietly();

    expect(array_column(app(OrphanListings::class)->check(1000, orphanShown()), 'cause', 'store_code'))->toBe(['jane_east' => 'association removed']);
});
