<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\PerformanceController;
use UAMSWeb\Aether\People\ListingsManagement\Performance\EntryListingDirectory;
use UAMSWeb\Aether\People\ListingsManagement\Performance\ListingDirectory;
use UAMSWeb\Aether\People\ListingsManagement\Performance\ListingInfo;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceExport;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceQuery;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceReport;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\CountingMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The statistics dashboard's report, query, listing directory and page.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/PerformanceReportTest.php
 */
covers(PerformanceReport::class, PerformanceExport::class, PerformanceQuery::class, ListingInfo::class, EntryListingDirectory::class, PerformanceController::class, ServiceProvider::class);

/**
 * The listings the tests count.
 *
 * `locations/1` is the west clinic's own listing, `locations/2` a provider at west, `locations/3` a provider at east, and
 * `locations/4` the east clinic's own listing.
 *
 * @return list<ListingInfo>
 */
function statsListings(): array
{
    return [
        new ListingInfo('locations/1', 'west', null, 'West Clinic', null, ['Cardiology', 'Oncology'], '2026-03-19'),
        new ListingInfo('locations/2', 'west', 'ann', 'West Clinic', 'Ann Lee', ['Cardiology'], '2026-03-19'),
        new ListingInfo('locations/3', 'east', 'bo', 'East Clinic', 'Bo Kim', [], '2026-03-19'),
        new ListingInfo('locations/4', 'east', null, 'East Clinic', null, ['Oncology'], '2026-03-19'),
    ];
}

/**
 * A report over these listings and figures.
 *
 * @param  list<ListingInfo>  $listings
 * @param  list<DailyMetric>  $figures
 * @param  ?array<string, list<string>>  $cover  The days each listing was answered for, none for one left out; null covers every listing for every day.
 * @param  ?InMemoryMetricStore  $store  The store to read, where a test has built one.
 */
function statsReport(array $listings, array $figures, ?array $cover = null, ?InMemoryMetricStore $store = null): PerformanceReport
{
    $store ??= new InMemoryMetricStore(new FixedRetention);

    foreach ($figures as $figure) {
        $store->save($figure, new DateTimeImmutable('2026-03-01'));
    }

    foreach ($listings as $listing) {
        $store->cover($listing->listing, $cover === null ? PerformanceReport::days('2026-01-20', '2026-03-19') : ($cover[$listing->listing] ?? []), new DateTimeImmutable('2026-03-01'));
    }

    $directory = new class($listings) implements ListingDirectory
    {
        /** @param list<ListingInfo> $listings */
        public function __construct(private array $listings) {}

        public function listings(): array
        {
            return $this->listings;
        }
    };

    return new PerformanceReport($directory, $store, new Access);
}

function statsSuper(): UserContract
{
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $user->id('stats-super');
    $user->email('super@example.com');
    $user->makeSuper();

    return $user;
}

/**
 * Sign in a user whose only permissions are these, and return them.
 */
function statsUser(string $id, string ...$permissions): UserContract
{
    // Built directly, because a second `Role::make()` after the facade is mocked has no expectation
    $role = new FileRole;
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $role->handle($id.'-role');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);
    $user->id($id);
    $user->email($id.'@example.com');
    $user->assignRole($id.'-role');

    return $user;
}

function statsMetric(string $location, string $metric, string $date, int $value): DailyMetric
{
    return new DailyMetric($location, $metric, $date, $value);
}

function statsQuery(string $from = '2026-03-01', string $to = '2026-03-14', bool $compare = true, string $clinic = '', string $provider = '', string $line = '', string $type = ''): PerformanceQuery
{
    return new PerformanceQuery($from, $to, $compare, $clinic, $provider, $line, $type);
}

/**
 * One measure of a built report.
 *
 * @param  array{measures: list<array{key: string, label: string, description: string, series: list<array{date: string, value: ?int}>, previous: list<array{date: string, value: ?int}>, total: int, previousTotal: ?int}>, ...}  $report
 * @return array{key: string, label: string, description: string, series: list<array{date: string, value: ?int}>, previous: list<array{date: string, value: ?int}>, total: int, previousTotal: ?int}
 */
function statsMeasure(array $report, string $key): array
{
    foreach ($report['measures'] as $measure) {
        if ($measure['key'] === $key) {
            return $measure;
        }
    }

    throw new RuntimeException('No measure '.$key.'.');
}

beforeEach(function (): void {
    Artisan::call('migrate');
    $this->travelTo('2026-03-20 12:00:00');
    $this->now = new DateTimeImmutable('2026-03-20 12:00:00', new DateTimeZone('UTC'));
});

test('a measure is the sum of its metrics over the range, with the period before it for comparison', function (): void {
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', '2026-03-02', 10),
        statsMetric('locations/1', 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH', '2026-03-02', 5),
        statsMetric('locations/2', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', '2026-03-02', 1),
        statsMetric('locations/1', 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH', '2026-03-02', 20),
        statsMetric('locations/1', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS', '2026-03-02', 40),
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/1', 'CALL_CLICKS', '2026-02-20', 4),
        statsMetric('locations/1', 'CALL_CLICKS', '2026-02-15', 6),
        statsMetric('locations/1', 'WEBSITE_CLICKS', '2026-03-05', 2),
        statsMetric('locations/1', 'BUSINESS_DIRECTION_REQUESTS', '2026-03-06', 7),
        statsMetric('locations/1', 'BUSINESS_BOOKINGS', '2026-03-07', 9),
        // Outside both periods
        statsMetric('locations/1', 'CALL_CLICKS', '2026-02-14', 100),
    ])->build(statsSuper(), statsQuery(), $this->now);

    $impressions = statsMeasure($report, 'impressions');
    $calls = statsMeasure($report, 'calls');

    expect($impressions['total'])->toBe(76)
        ->and($impressions['previousTotal'])->toBe(0)
        ->and(array_column($impressions['series'], 'date')[0])->toBe('2026-03-01')
        ->and($impressions['series'][1])->toBe(['date' => '2026-03-02', 'value' => 76])
        ->and(count($impressions['series']))->toBe(14)
        ->and(count($impressions['previous']))->toBe(14)
        ->and($impressions['previous'][0]['date'])->toBe('2026-02-15')
        ->and($calls['total'])->toBe(3)
        ->and($calls['previousTotal'])->toBe(10)
        ->and($calls['previous'][0])->toBe(['date' => '2026-02-15', 'value' => 6])
        ->and([$calls['label'], $calls['description']])->toBe(['Calls', 'Times someone chose the call button on a listing.'])
        ->and([$impressions['label'], $impressions['description']])->toBe(['Listing impressions', 'Times a listing appeared in Google Search or Maps results. A person who sees two listings counts twice.'])
        ->and([statsMeasure($report, 'website')['label'], statsMeasure($report, 'website')['description']])->toBe(['Website clicks', 'Times someone chose the website link on a listing.'])
        ->and([statsMeasure($report, 'directions')['label'], statsMeasure($report, 'directions')['description']])->toBe(['Direction requests', 'Times someone asked for directions to a listing.'])
        ->and([statsMeasure($report, 'bookings')['label'], statsMeasure($report, 'bookings')['description']])->toBe(['Bookings', 'Appointments booked from a listing.'])
        ->and([$report['from'], $report['to']])->toBe(['2026-03-01', '2026-03-14'])
        ->and(statsMeasure($report, 'website')['total'])->toBe(2)
        ->and(statsMeasure($report, 'directions')['total'])->toBe(7)
        ->and(statsMeasure($report, 'bookings')['total'])->toBe(9)
        ->and($report['previousFrom'])->toBe('2026-02-15')
        ->and($report['previousTo'])->toBe('2026-02-28');
});

test('a report without a comparison carries no previous period', function (): void {
    $report = statsReport(statsListings(), [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3)])->build(statsSuper(), statsQuery(compare: false), $this->now);

    expect(statsMeasure($report, 'calls')['previous'])->toBe([])
        ->and(statsMeasure($report, 'calls')['previousTotal'])->toBeNull()
        ->and($report['previousFrom'])->toBeNull();
});

test('days Google has not finalized are marked and left out of the totals, never drawn as zero', function (): void {
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-13', 2),
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-14', 50),
    ])->build(statsSuper(), statsQuery(), $this->now);

    $calls = statsMeasure($report, 'calls');

    expect($report['finalThrough'])->toBe('2026-03-13')
        ->and($report['provisionalDays'])->toBe(['2026-03-14'])
        ->and($calls['total'])->toBe(2)
        ->and($calls['series'][12])->toBe(['date' => '2026-03-13', 'value' => 2])
        ->and($calls['series'][13])->toBe(['date' => '2026-03-14', 'value' => null]);
});

test('a listing read only part of the way keeps the days after it not final', function (): void {
    $listings = statsListings();
    $listings[1] = new ListingInfo('locations/2', 'west', 'ann', 'West Clinic', 'Ann Lee', ['Cardiology'], '2026-03-08');
    $report = statsReport(array_values($listings), [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-10', 4)])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['finalThrough'])->toBe('2026-03-08')
        ->and(statsMeasure($report, 'calls')['total'])->toBe(0)
        ->and(statsMeasure($report, 'calls')['series'][9]['value'])->toBeNull();
});

test('a listing not read yet is counted and shows no figures', function (): void {
    $listings = [new ListingInfo('locations/1', 'west', null, 'West Clinic', null, [], null)];
    $report = statsReport($listings, [])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['unread'])->toBe(1)
        ->and($report['listings'])->toBe(1)
        ->and($report['finalThrough'])->toBe('2026-03-13');
});

test('each filter narrows every measure and the roll-ups', function (array $filters, int $listings, int $calls): void {
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 1),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 10),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
        statsMetric('locations/4', 'CALL_CLICKS', '2026-03-05', 1000),
    ])->build(statsSuper(), statsQuery(...array_map(Values::str(...), $filters)), $this->now);

    expect($report['listings'])->toBe($listings)
        ->and(statsMeasure($report, 'calls')['total'])->toBe($calls);
})->with([
    'none' => [[], 4, 1111],
    'a clinic' => [['clinic' => 'west'], 2, 11],
    'a provider' => [['provider' => 'bo'], 1, 100],
    'a service line' => [['line' => 'Oncology'], 2, 1001],
    'no service line' => [['line' => PerformanceReport::NO_LINE], 1, 100],
    'location listings' => [['type' => 'location'], 2, 1001],
    'provider listings' => [['type' => 'provider'], 2, 110],
    'a clinic and a type' => [['clinic' => 'east', 'type' => 'provider'], 1, 100],
    'nothing matching' => [['clinic' => 'west', 'provider' => 'bo'], 0, 0],
]);

test('a clinic is its location listing plus its providers, and the system total every listing', function (): void {
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 1),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 10),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
        statsMetric('locations/4', 'CALL_CLICKS', '2026-03-05', 1000),
    ])->build(statsSuper(), statsQuery(), $this->now);

    $clinics = array_column($report['clinics'], null, 'id');

    expect($clinics['west']['totals']['calls'])->toBe(11)
        ->and($clinics['west']['listings'])->toBe(2)
        ->and($clinics['east']['totals']['calls'])->toBe(1100)
        ->and(array_sum(array_column(array_column($report['clinics'], 'totals'), 'calls')))->toBe(statsMeasure($report, 'calls')['total'])
        ->and(array_column($report['locations'], 'label'))->toBe(['Ann Lee at West Clinic', 'Bo Kim at East Clinic', 'East Clinic', 'West Clinic']);
});

test('a listing counts in each of its service lines, so the groups overlap, and one with none has its own group', function (): void {
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 1),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 10),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
        statsMetric('locations/4', 'CALL_CLICKS', '2026-03-05', 1000),
    ])->build(statsSuper(), statsQuery(), $this->now);

    $lines = array_column($report['serviceLines'], null, 'label');

    expect(array_keys($lines))->toBe(['Cardiology', 'No service line', 'Oncology'])
        ->and($lines['Cardiology']['totals']['calls'])->toBe(11)
        ->and($lines['Oncology']['totals']['calls'])->toBe(1001)
        ->and($lines['No service line']['totals']['calls'])->toBe(100)
        ->and($lines['No service line']['id'])->toBe(PerformanceReport::NO_LINE)
        ->and(array_sum(array_column(array_column($report['serviceLines'], 'totals'), 'calls')))->toBe(1112);
});

test('a user sees only the listings their entries cover, in the numbers and in the filter choices', function (): void {
    app()->instance(EntryScope::class, new InMemoryEntryScope(['scoped' => ['west']]));
    $user = statsUser('scoped', 'view performance metrics');
    $report = statsReport(statsListings(), [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 1),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
    ])->build($user, statsQuery(), $this->now);

    expect($report['listings'])->toBe(2)
        ->and(statsMeasure($report, 'calls')['total'])->toBe(1)
        ->and(array_column($report['options']['clinics'], 'value'))->toBe(['west'])
        ->and(array_column($report['options']['providers'], 'value'))->toBe(['ann']);
});

test('a user with no entry scope bound sees nothing', function (): void {
    $user = statsUser('plain', 'view performance metrics');
    $report = statsReport(statsListings(), [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 1)])->build($user, statsQuery(), $this->now);

    expect($report['listings'])->toBe(0)
        ->and(statsMeasure($report, 'calls')['total'])->toBe(0)
        ->and($report['options']['clinics'])->toBe([]);
});

test('the filter choices list each clinic, provider and service line once, sorted by name', function (): void {
    $report = statsReport(statsListings(), [])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['options'])->toBe([
        'owners' => [['value' => '', 'label' => 'Listings']],
        'clinics' => [['value' => 'east', 'label' => 'East Clinic'], ['value' => 'west', 'label' => 'West Clinic']],
        'providers' => [['value' => 'ann', 'label' => 'Ann Lee'], ['value' => 'bo', 'label' => 'Bo Kim']],
        'serviceLines' => [['value' => 'Cardiology', 'label' => 'Cardiology'], ['value' => PerformanceReport::NO_LINE, 'label' => 'No service line'], ['value' => 'Oncology', 'label' => 'Oncology']],
    ]);
});

test('the daily rows hold only final days, a row per listing, measure and day, in order', function (): void {
    $rows = iterator_to_array(statsReport(statsListings(), [
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-04', 2),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-03', 1),
        statsMetric('locations/2', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', '2026-03-03', 5),
        statsMetric('locations/2', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS', '2026-03-03', 6),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-14', 99),
    ])->rows(statsSuper(), statsQuery(provider: 'ann'), $this->now), false);

    expect($rows)->toBe([
        ['2026-03-03', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Listing impressions', 11, ''],
        ['2026-03-03', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Calls', 1, ''],
        ['2026-03-04', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Calls', 2, ''],
    ]);
});

test('the daily rows leave out listings the user may not see', function (): void {
    $rows = iterator_to_array(statsReport(statsListings(), [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-03', 1)])->rows(statsUser('nobody', 'export performance metrics'), statsQuery(), $this->now), false);

    expect($rows)->toBe([]);
});

test('the query takes the dates and filters it is given and falls back to the last four weeks otherwise', function (): void {
    $today = new DateTimeImmutable('2026-03-20 12:00:00', new DateTimeZone('UTC'));
    $read = static fn (array $query): PerformanceQuery => PerformanceQuery::fromRequest(Request::create('/', 'GET', $query), $today);

    expect($read([]))->toEqual(new PerformanceQuery('2026-02-14', '2026-03-13', true))
        ->and($read(['from' => '2026-01-01', 'to' => '2026-01-31', 'compare' => '0', 'clinic' => 'west', 'provider' => 'ann', 'service_line' => 'Oncology', 'type' => 'provider']))
        ->toEqual(new PerformanceQuery('2026-01-01', '2026-01-31', false, 'west', 'ann', 'Oncology', 'provider'))
        ->and($read(['from' => '2026-02-31', 'to' => 'later'])->to)->toBe('2026-03-13')
        ->and($read(['from' => '2026-02-31'])->from)->toBe('2026-02-14')
        ->and($read(['from' => '2026-03-10', 'to' => '2026-03-01']))->toEqual(new PerformanceQuery('2026-03-01', '2026-03-10', true))
        ->and($read(['type' => 'both'])->type)->toBe('')
        ->and($read(['type' => 'location'])->type)->toBe('location')
        ->and($read(['compare' => '1'])->compare)->toBeTrue();
});

test('a range longer than two years is cut to its latest days', function (): void {
    $today = new DateTimeImmutable('2026-03-20 12:00:00', new DateTimeZone('UTC'));
    $query = PerformanceQuery::fromRequest(Request::create('/', 'GET', ['from' => '2020-01-01', 'to' => '2026-03-01']), $today);

    expect($query->to)->toBe('2026-03-01')
        ->and(count(PerformanceReport::days($query->from, $query->to)))->toBe(731)
        ->and(PerformanceQuery::fromRequest(Request::create('/', 'GET', ['from' => '2024-03-01', 'to' => '2026-03-01']), $today)->from)->toBe('2024-03-01')
        ->and(PerformanceQuery::fromRequest(Request::create('/', 'GET', ['from' => '2024-02-29', 'to' => '2026-03-01']), $today)->from)->toBe('2024-03-01')
        ->and(PerformanceQuery::fromRequest(Request::create('/', 'GET', ['from' => '2024-03-02', 'to' => '2026-03-01']), $today)->from)->toBe('2024-03-02');
});

test('the previous period has the same length and ends the day before', function (): void {
    $query = new PerformanceQuery('2026-03-08', '2026-03-14');

    expect($query->previousFrom())->toBe('2026-03-01')
        ->and($query->previousTo())->toBe('2026-03-07')
        ->and(new PerformanceQuery('2026-03-01', '2026-03-01')->previousFrom())->toBe('2026-02-28');
});

test('the query string carries only what was chosen', function (): void {
    expect(new PerformanceQuery('2026-03-01', '2026-03-14', false)->toQuery())->toBe(['from' => '2026-03-01', 'to' => '2026-03-14', 'compare' => '0'])
        ->and(new PerformanceQuery('2026-03-01', '2026-03-14', true, 'west', 'ann', 'Oncology', 'provider')->toQuery())
        ->toBe(['from' => '2026-03-01', 'to' => '2026-03-14', 'compare' => '1', 'clinic' => 'west', 'provider' => 'ann', 'service_line' => 'Oncology', 'type' => 'provider']);
});

/**
 * The listings the tests count, the west clinic's two owned by `north` and the east clinic's two by `south`.
 *
 * @return list<ListingInfo>
 */
function statsOwnedListings(): array
{
    return array_map(static fn (ListingInfo $listing): ListingInfo => new ListingInfo(
        $listing->listing,
        $listing->locationEntryId,
        $listing->providerEntryId,
        $listing->clinic,
        $listing->provider,
        $listing->serviceLines,
        $listing->readThrough,
        $listing->locationEntryId === 'west' ? 'north' : 'south',
        $listing->locationEntryId === 'west' ? 'North Health' : 'South Health',
    ), statsListings());
}

/**
 * The calls each listing has, so every owner and every listing has a total of its own.
 *
 * @return list<DailyMetric>
 */
function statsOwnedFigures(): array
{
    return [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 4),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
        statsMetric('locations/4', 'CALL_CLICKS', '2026-03-06', 200),
    ];
}

/**
 * The rows of a rollup as label => the calls it counts.
 *
 * @param  list<array{id: string, label: string, listings: int, totals: array<string, int>}>  $rollup
 * @return array<string, int>
 */
function statsCalls(array $rollup): array
{
    $calls = [];

    foreach ($rollup as $row) {
        $calls[$row['label']] = $row['totals']['calls'];
    }

    return $calls;
}

test('listings of two owners are never totalled together', function (): void {
    $report = statsReport(statsOwnedListings(), statsOwnedFigures())->build(statsSuper(), statsQuery(compare: false), $this->now);

    // No chart, and no number anywhere that is the 307 the four listings add up to
    expect($report['combined'])->toBeFalse()
        ->and($report['measures'])->toBe([])
        ->and(statsCalls($report['owners']))->toBe(['North Health' => 7, 'South Health' => 300])
        ->and(statsCalls($report['clinics']))->toBe(['East Clinic (South Health)' => 300, 'West Clinic (North Health)' => 7])
        ->and(statsCalls($report['locations']))->toBe(['Ann Lee at West Clinic (North Health)' => 4, 'Bo Kim at East Clinic (South Health)' => 100, 'East Clinic (South Health)' => 200, 'West Clinic (North Health)' => 3])
        ->and($report['measureColumns'])->toBe([
            ['key' => 'impressions', 'label' => 'Listing impressions'],
            ['key' => 'website', 'label' => 'Website clicks'],
            ['key' => 'calls', 'label' => 'Calls'],
            ['key' => 'directions', 'label' => 'Direction requests'],
            ['key' => 'bookings', 'label' => 'Bookings'],
        ])
        ->and(array_map(static fn (array $row): int => $row['listings'], $report['owners']))->toBe([2, 2])
        ->and(array_column($report['options']['owners'], 'label'))->toBe(['North Health', 'South Health']);

    foreach ([...$report['owners'], ...$report['clinics'], ...$report['serviceLines'], ...$report['locations']] as $row) {
        expect($row['totals']['calls'])->not->toBe(307);
    }
});

test('a service line shared by two owners is one row for each, never one for both', function (): void {
    $report = statsReport(statsOwnedListings(), statsOwnedFigures())->build(statsSuper(), statsQuery(compare: false), $this->now);

    // Oncology is on the west clinic's listing (north) and the east clinic's (south)
    expect(statsCalls($report['serviceLines']))->toBe(['Cardiology (North Health)' => 7, 'No service line (South Health)' => 100, 'Oncology (North Health)' => 3, 'Oncology (South Health)' => 200])
        // The bar keeps one owner's group apart from another's of the same name
        ->and(array_column($report['serviceLines'], 'id'))->toContain('north|Oncology', 'south|Oncology');
});

test('choosing one owner gives it a chart of its own listings only', function (): void {
    $report = statsReport(statsOwnedListings(), statsOwnedFigures())->build(statsSuper(), new PerformanceQuery('2026-03-01', '2026-03-14', false, owner: 'south'), $this->now);

    expect($report['combined'])->toBeTrue()
        ->and($report['listings'])->toBe(2)
        ->and(statsMeasure($report, 'calls')['total'])->toBe(300)
        ->and(statsCalls($report['clinics']))->toBe(['East Clinic' => 300])
        ->and(statsCalls($report['owners']))->toBe(['South Health' => 300]);
});

test('listings with no owner known count as one owner', function (): void {
    $report = statsReport(statsListings(), statsOwnedFigures())->build(statsSuper(), statsQuery(compare: false), $this->now);

    expect($report['combined'])->toBeTrue()
        ->and(statsMeasure($report, 'calls')['total'])->toBe(307)
        ->and(statsCalls($report['owners']))->toBe(['Listings' => 307])
        // No owner to name, so no row carries an empty one
        ->and(array_keys(statsCalls($report['clinics'])))->toBe(['East Clinic', 'West Clinic']);
});

test('an owner with no name adds none to its rows', function (): void {
    $listings = array_map(static fn (ListingInfo $listing): ListingInfo => new ListingInfo(
        $listing->listing,
        $listing->locationEntryId,
        $listing->providerEntryId,
        $listing->clinic,
        $listing->provider,
        $listing->serviceLines,
        $listing->readThrough,
        $listing->owner,
        $listing->owner === 'south' ? '' : $listing->ownerLabel,
    ), statsOwnedListings());
    $report = statsReport($listings, statsOwnedFigures())->build(statsSuper(), statsQuery(compare: false), $this->now);

    expect(array_keys(statsCalls($report['clinics'])))->toBe(['East Clinic', 'West Clinic (North Health)']);
});

test('the owner is read from the request and kept in the query', function (): void {
    $query = PerformanceQuery::fromRequest(Request::create('/', 'GET', ['owner' => 'south', 'from' => '2026-03-01', 'to' => '2026-03-14']), $this->now);

    expect($query->owner)->toBe('south')
        ->and($query->toQuery()['owner'])->toBe('south')
        ->and(PerformanceQuery::fromRequest(Request::create('/', 'GET'), $this->now)->toQuery())->not->toHaveKey('owner')
        ->and($query->keeps(statsOwnedListings()[0]))->toBeFalse()
        ->and($query->keeps(statsOwnedListings()[2]))->toBeTrue();
});

test('an export of two owners totals each owner on its own', function (): void {
    app()->instance(PerformanceReport::class, statsReport(statsOwnedListings(), statsOwnedFigures()));
    test()->actingAs(statsSuper());

    $body = test()->get(Values::str(cp_route('listings-management.performance.export')).'?from=2026-03-01&to=2026-03-14&rollup=1')->assertOk()->streamedContent();
    [$csv] = explode("\n\nCoverage\n", $body, 2);

    expect($csv)->toBe("Date,Owner,Measure,Value\n2026-03-05,\"North Health\",Calls,7\n2026-03-05,\"South Health\",Calls,100\n2026-03-06,\"South Health\",Calls,200");
});

test('the directory gives both account groups of a silo one owner, and any other group its own', function (): void {
    config()->set('aether-listings-management.silos', [
        'uams' => ['brand' => null, 'accounts' => ['location' => 'accounts/1', 'provider' => 'accounts/2']],
        'partner' => ['brand' => 'partner', 'accounts' => ['location' => 'accounts/3', 'provider' => 'accounts/3']],
        'rival' => ['brand' => 'rival', 'accounts' => ['location' => 'accounts/3', 'provider' => 'accounts/5']],
    ]);

    foreach (['accounts/1' => 'locations/1', 'accounts/2' => 'locations/2', 'accounts/3' => 'locations/3', 'accounts/4' => 'locations/4'] as $account => $listing) {
        MetricSyncRecord::query()->create(['account' => $account, 'listing' => $listing, 'status' => 'pending']);
    }

    $owners = array_map(static fn (ListingInfo $listing): array => [$listing->owner, $listing->ownerLabel], app(ListingDirectory::class)->listings());

    // accounts/3 is claimed by two silos, so nothing says which owns it
    expect($owners)->toBe([['uams', 'uams'], ['uams', 'uams'], ['accounts/3', 'accounts/3'], ['accounts/4', 'accounts/4']]);
});

test('a listing is called by its provider and clinic, or the clinic alone', function (): void {
    expect(statsListings()[1]->label())->toBe('Ann Lee at West Clinic')
        ->and(statsListings()[0]->label())->toBe('West Clinic')
        ->and(statsListings()[1]->isProvider())->toBeTrue()
        ->and(statsListings()[0]->isProvider())->toBeFalse();
});

test('the directory names each listing and its service lines from the entries it belongs to', function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ['title' => 'West Clinic', 'lines' => ['oncology', 'heart-care']]);
    ListingContent::entry('people', 'ann', ['title' => 'Ann Lee', 'lines' => 'clinical_locations-cardiology-entry']);
    ListingContent::entry('clinical_locations', 'cardiology-entry', ['title' => 'Cardiology']);
    ListingContent::entry('people', 'bo', ['title' => 'Bo Kim', 'lines' => ['', 'oncology', 'oncology']]);
    config()->set('aether-listings-management.content.service_line_field', 'lines');
    MetricSyncRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/1', 'status' => 'done', 'read_through' => '2026-03-10', 'location_entry_id' => 'clinical_locations-west', 'provider_entry_id' => null]);
    MetricSyncRecord::query()->create(['account' => 'accounts/2', 'listing' => 'locations/2', 'status' => 'pending', 'location_entry_id' => 'clinical_locations-west', 'provider_entry_id' => 'people-ann']);
    MetricSyncRecord::query()->create(['account' => 'accounts/2', 'listing' => 'locations/3', 'status' => 'pending']);
    MetricSyncRecord::query()->create(['account' => 'accounts/2', 'listing' => 'locations/4', 'status' => 'pending', 'location_entry_id' => 'missing', 'provider_entry_id' => 'people-bo']);

    $listings = app(ListingDirectory::class)->listings();

    expect($listings)->toHaveCount(4)
        ->and(app(ListingDirectory::class))->toBeInstanceOf(EntryListingDirectory::class)
        ->and($listings[3])->toEqual(new ListingInfo('locations/4', 'missing', 'people-bo', 'locations/4', 'Bo Kim', ['Oncology'], null, 'accounts/2', 'accounts/2'))
        ->and($listings[0])->toEqual(new ListingInfo('locations/1', 'clinical_locations-west', null, 'West Clinic', null, ['Oncology', 'Heart Care'], '2026-03-10', 'accounts/1', 'accounts/1'))
        ->and($listings[1])->toEqual(new ListingInfo('locations/2', 'clinical_locations-west', 'people-ann', 'West Clinic', 'Ann Lee', ['Cardiology'], null, 'accounts/2', 'accounts/2'))
        ->and($listings[2])->toEqual(new ListingInfo('locations/3', null, null, 'locations/3', null, [], null, 'accounts/2', 'accounts/2'));
});

test('the page is shown to a user holding the permission', function (): void {
    app()->instance(ListingDirectory::class, new class implements ListingDirectory
    {
        public function listings(): array
        {
            return statsListings();
        }
    });
    app()->instance(EntryScope::class, new InMemoryEntryScope(['viewer' => null]));

    $url = Values::str(cp_route('listings-management.performance'));

    $this->actingAs(statsUser('viewer', 'view performance metrics'));
    $page = Values::arr($this->get($url.'?from=2026-03-01&to=2026-03-14&clinic=west', ['X-Inertia' => 'true'])->assertOk()->json());
    $props = Values::arr($page['props'] ?? null);
    $report = Values::arr($props['report'] ?? null);

    expect($page['component'] ?? null)->toBe('listings-management::Performance')
        ->and($report['listings'])->toBe(2)
        ->and(Values::arr($props['filters'] ?? null)['clinic'])->toBe('west')
        ->and($props['exportUrl'])->toBeNull()
        ->and($props['url'])->toBe(Values::str(cp_route('listings-management.performance')))
        ->and($props['filters'])->toBe(['from' => '2026-03-01', 'to' => '2026-03-14', 'compare' => true, 'clinic' => 'west', 'provider' => '', 'service_line' => '', 'type' => '', 'owner' => ''])
        ->and($props['unconfigured'])->toBeFalse()
        ->and($props['lagDays'])->toBe(PerformanceReport::LAG_DAYS)
        ->and($props['noServiceLine'])->toBe(PerformanceReport::NO_LINE);
});

test('a site that bound no entry scope tells the user why they see nothing', function (): void {
    app()->instance(ListingDirectory::class, new class implements ListingDirectory
    {
        public function listings(): array
        {
            return statsListings();
        }
    });
    $this->actingAs(statsUser('viewer', 'view performance metrics'));

    $props = Values::arr(Values::arr($this->get(Values::str(cp_route('listings-management.performance')), ['X-Inertia' => 'true'])->assertOk()->json())['props'] ?? null);

    expect($props['unconfigured'])->toBeTrue()
        ->and(Values::arr($props['report'] ?? null)['listings'])->toBe(0);
});

test('the page is refused to a user without the permission', function (): void {
    $this->actingAs(statsUser('stranger', 'access cp'));

    $this->get(Values::str(cp_route('listings-management.performance')))->assertRedirect();
});

test('a mix of read and unread listings counts only the unread as unread', function (): void {
    $listings = statsListings();
    $listings[2] = new ListingInfo('locations/3', 'east', 'bo', 'East Clinic', 'Bo Kim', [], null);
    $report = statsReport(array_values($listings), [])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['unread'])->toBe(1)
        ->and($report['listings'])->toBe(4);
});

test('a listing with no clinic entry is rolled up under no clinic id', function (): void {
    $report = statsReport([new ListingInfo('locations/1', null, null, 'Loose Listing', null, [], '2026-03-19')], [])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['clinics'])->toBe([['id' => '', 'label' => 'Loose Listing', 'listings' => 1, 'totals' => ['impressions' => 0, 'website' => 0, 'calls' => 0, 'directions' => 0, 'bookings' => 0]]]);
});

test('the figures of the last final day count in the totals, the roll-ups and the rows', function (): void {
    $figures = [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-13', 2), statsMetric('locations/1', 'CALL_CLICKS', '2026-03-14', 50)];
    $report = statsReport(statsListings(), $figures);
    $built = $report->build(statsSuper(), statsQuery(), $this->now);
    $rows = iterator_to_array($report->rows(statsSuper(), statsQuery(), $this->now), false);

    expect(array_column(array_column($built['clinics'], 'totals'), 'calls'))->toBe([0, 2])
        ->and($rows)->toBe([['2026-03-13', 'West Clinic', '', 'location', 'Cardiology; Oncology', 'Calls', 2, '']]);
});

test('numeric ids and names stay text, and the choices sort by name without regard to case', function (): void {
    $listings = [
        new ListingInfo('locations/1', '7', '8', 'beta clinic', 'Zed', ['100'], '2026-03-19'),
        new ListingInfo('locations/2', '9', null, 'Alpha clinic', null, [], '2026-03-19'),
        new ListingInfo('locations/3', '10', null, 'clinic 10', null, [], '2026-03-19'),
        new ListingInfo('locations/4', '11', null, 'clinic 9', null, [], '2026-03-19'),
    ];
    $report = statsReport($listings, [])->build(statsSuper(), statsQuery(), $this->now);

    expect($report['options']['clinics'])->toBe([['value' => '9', 'label' => 'Alpha clinic'], ['value' => '7', 'label' => 'beta clinic'], ['value' => '11', 'label' => 'clinic 9'], ['value' => '10', 'label' => 'clinic 10']])
        ->and($report['options']['providers'])->toBe([['value' => '8', 'label' => 'Zed']])
        ->and($report['options']['serviceLines'])->toBe([['value' => '100', 'label' => '100'], ['value' => PerformanceReport::NO_LINE, 'label' => 'No service line']])
        ->and(array_column($report['clinics'], 'id'))->toBe(['9', '7', '10', '11'])
        ->and(array_column($report['serviceLines'], 'id'))->toBe(['100', PerformanceReport::NO_LINE]);
});

test('an export reads the listings in groups of 200', function (): void {
    $listings = array_map(static fn (int $number): ListingInfo => new ListingInfo('locations/'.$number, 'west', null, 'West Clinic', null, [], '2026-03-19'), range(1, 402));
    $store = new CountingMetricStore(new InMemoryMetricStore(new FixedRetention));
    $directory = new class($listings) implements ListingDirectory
    {
        /** @param list<ListingInfo> $listings */
        public function __construct(private array $listings) {}

        public function listings(): array
        {
            return $this->listings;
        }
    };

    iterator_to_array(new PerformanceReport($directory, $store, new Access)->rows(statsSuper(), statsQuery(), $this->now), false);

    expect($store->ranges)->toBe([200, 200, 2]);
});

test('the page offers the export to a user who may export', function (): void {
    app()->instance(ListingDirectory::class, new class implements ListingDirectory
    {
        public function listings(): array
        {
            return [];
        }
    });
    app()->instance(EntryScope::class, new InMemoryEntryScope(['viewer' => null, 'exporter' => null]));

    $url = Values::str(cp_route('listings-management.performance'));
    $exportUrl = static fn (): mixed => Values::arr(Values::arr(test()->get($url.'?from=2026-03-01&to=2026-03-14', ['X-Inertia' => 'true'])->assertOk()->json())['props'] ?? null)['exportUrl'];

    $this->actingAs(statsUser('exporter', 'view performance metrics', 'export performance metrics'));
    expect($exportUrl())->toContain('listings-management/performance/export?')->toContain('from=2026-03-01')->toContain('compare=1');

});

test('the page withholds the export from a user who may not export', function (): void {
    app()->instance(ListingDirectory::class, new class implements ListingDirectory
    {
        public function listings(): array
        {
            return [];
        }
    });
    app()->instance(EntryScope::class, new InMemoryEntryScope(['viewer' => null]));
    $this->actingAs(statsUser('viewer', 'view performance metrics'));

    $page = Values::arr($this->get(Values::str(cp_route('listings-management.performance')), ['X-Inertia' => 'true'])->assertOk()->json());

    expect(Values::arr($page['props'] ?? null)['exportUrl'])->toBeNull();
});

test('the page is routed behind the permission', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.listings-management.performance');

    expect($route?->getActionName())->toBe(PerformanceController::class.'@index')
        ->and($route?->uri())->toEndWith('listings-management/performance')
        ->and($route?->gatherMiddleware())->toContain('can:view performance metrics');
});

/**
 * Serve an export of the standard listings and these figures to a user, and read the file back.
 *
 * @param  list<DailyMetric>  $figures
 * @return list<list<string|null>> The rows of the file, header first.
 */
/**
 * An export read as rows, the header first.
 *
 * @param  list<DailyMetric>  $figures
 * @param  ?array<string, list<string>>  $cover
 * @return list<list<string|null>>
 */
function statsExport(UserContract $user, string $query = 'from=2026-03-01&to=2026-03-14', array $figures = [], ?array $cover = null): array
{
    return statsExportParts($user, $query, $figures, $cover)['rows'];
}

/**
 * An export read as its header and rows, and the coverage sentences below them.
 *
 * @param  list<DailyMetric>  $figures
 * @param  ?array<string, list<string>>  $cover
 * @return array{rows: list<list<string|null>>, notes: list<string>}
 */
function statsExportParts(UserContract $user, string $query = 'from=2026-03-01&to=2026-03-14', array $figures = [], ?array $cover = null): array
{
    app()->instance(PerformanceReport::class, statsReport(statsListings(), $figures, $cover));
    test()->actingAs($user);

    $response = test()->get(Values::str(cp_route('listings-management.performance.export')).'?'.$query)->assertOk();
    [$body, $notes] = explode("\n\nCoverage\n", $response->streamedContent(), 2) + ['', ''];
    $parse = static fn (string $text): array => array_values(array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", $text), static fn (string $line): bool => $line !== '')));

    return ['rows' => $parse($body), 'notes' => array_map(static fn (array $row): string => (string) $row[0], $parse($notes))];
}

test('an export has a header and the daily rows of the range', function (): void {
    $rows = statsExport(statsSuper(), figures: [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-02', 2),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-20', 9),
    ]);

    expect($rows)->toBe([
        ['Date', 'Clinic', 'Provider', 'Listing type', 'Service lines', 'Measure', 'Value', 'Owner'],
        ['2026-03-05', 'West Clinic', '', 'location', 'Cardiology; Oncology', 'Calls', '3', ''],
        ['2026-03-02', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Calls', '2', ''],
    ]);
});

test('an export of a range and filters totals what the dashboard shows for them', function (): void {
    $figures = [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 4),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-06', 100),
        statsMetric('locations/1', 'WEBSITE_CLICKS', '2026-03-07', 8),
        statsMetric('locations/2', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', '2026-03-07', 6),
    ];
    $rows = statsExport(statsSuper(), 'from=2026-03-01&to=2026-03-14&clinic=west', $figures);
    $dashboard = statsReport(statsListings(), $figures)->build(statsSuper(), statsQuery(clinic: 'west'), $this->now);
    $totals = [];

    foreach (array_slice($rows, 1) as $row) {
        $totals[$row[5]] = ($totals[$row[5]] ?? 0) + (int) $row[6];
    }

    ksort($totals);

    expect($totals)->toBe(['Calls' => 7, 'Listing impressions' => 6, 'Website clicks' => 8])
        ->and($totals['Calls'])->toBe(statsMeasure($dashboard, 'calls')['total'])
        ->and($totals['Website clicks'])->toBe(statsMeasure($dashboard, 'website')['total'])
        ->and($totals['Listing impressions'])->toBe(statsMeasure($dashboard, 'impressions')['total']);
});

test('an export with the totals option gives one row per day and measure', function (): void {
    $rows = statsExport(statsSuper(), 'from=2026-03-01&to=2026-03-14&rollup=1', [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 4),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-02', 5),
        statsMetric('locations/1', 'WEBSITE_CLICKS', '2026-03-05', 1),
    ]);

    expect($rows)->toBe([['Date', 'Owner', 'Measure', 'Value'], ['2026-03-02', '', 'Calls', '5'], ['2026-03-05', '', 'Calls', '7'], ['2026-03-05', '', 'Website clicks', '1']]);
});

test('the totals list the owners of a day in order, each by its name as text', function (): void {
    $row = static fn (string $owner): array => ['2026-03-05', 'Clinic', '', 'location', '', 'Calls', 1, $owner];

    expect(PerformanceExport::rollup([$row('South Health'), $row('12'), $row('North Health')]))->toBe([
        ['2026-03-05', '12', 'Calls', 1],
        ['2026-03-05', 'North Health', 'Calls', 1],
        ['2026-03-05', 'South Health', 'Calls', 1],
    ]);
});

test('an export is named for its range, and for its totals', function (): void {
    app()->instance(PerformanceReport::class, statsReport(statsListings(), []));
    $this->actingAs(statsSuper());
    $url = Values::str(cp_route('listings-management.performance.export'));

    expect($this->get($url.'?from=2026-03-01&to=2026-03-14')->headers->get('content-disposition'))->toContain('listing-statistics-2026-03-01-to-2026-03-14.csv')
        ->and($this->get($url.'?from=2026-03-01&to=2026-03-14&rollup=1')->headers->get('content-disposition'))->toContain('listing-statistics-2026-03-01-to-2026-03-14-totals.csv')
        ->and($this->get($url.'?from=2026-03-01&to=2026-03-14')->headers->get('content-type'))->toContain('text/csv');
});

test('an export holds only the listings the user may see', function (): void {
    app()->instance(EntryScope::class, new InMemoryEntryScope(['scoped' => ['west']]));
    $rows = statsExport(statsUser('scoped', 'view performance metrics', 'export performance metrics'), figures: [
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/3', 'CALL_CLICKS', '2026-03-05', 100),
    ]);

    expect(array_column(array_slice($rows, 1), 5))->toBe(['Calls'])
        ->and(array_column(array_slice($rows, 1), 6))->toBe(['3']);
});

test('a user without the export permission receives no file', function (): void {
    app()->instance(PerformanceReport::class, statsReport(statsListings(), [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3)]));
    app()->instance(EntryScope::class, new InMemoryEntryScope(['viewer' => null]));
    $this->actingAs(statsUser('viewer', 'view performance metrics'));

    $this->get(Values::str(cp_route('listings-management.performance.export')).'?from=2026-03-01&to=2026-03-14')->assertRedirect();
});

test('the export is routed behind its permission', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.listings-management.performance.export');

    expect($route?->getActionName())->toBe(PerformanceController::class.'@export')
        ->and($route?->uri())->toEndWith('listings-management/performance/export')
        ->and($route?->gatherMiddleware())->toContain('can:export performance metrics')
        ->and($route?->gatherMiddleware())->not->toContain('can:view performance metrics');
});

test('a cell that a spreadsheet would run as a formula is written as text', function (string $cell): void {
    expect(PerformanceExport::safe($cell))->toBe("'".$cell);
})->with(['=SUM(A1)', '+1', '-1', '@cmd', "\tcell", "\rcell"]);

test('a cell that is plain text is written as it is', function (string $cell): void {
    expect(PerformanceExport::safe($cell))->toBe($cell);
})->with(['West Clinic', '', 'a=b', "o'clock", '1+1', '2026-03-05']);

test('an export neutralizes a formula in a clinic name and keeps the numbers as numbers', function (): void {
    $listing = new ListingInfo('locations/1', 'west', null, '=HYPERLINK("x")', null, ['+Cardiology'], '2026-03-19');
    $store = new InMemoryMetricStore(new FixedRetention);
    $store->save(statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3), new DateTimeImmutable('2026-03-01'));

    $directory = new class([$listing]) implements ListingDirectory
    {
        /** @param list<ListingInfo> $listings */
        public function __construct(private array $listings) {}

        public function listings(): array
        {
            return $this->listings;
        }
    };
    $stream = fopen('php://memory', 'w+b') ?: throw new RuntimeException('No stream.');
    $rows = new PerformanceReport($directory, $store, new Access)->rows(statsSuper(), statsQuery(), $this->now);

    PerformanceExport::write($stream, PerformanceExport::DAILY_HEADER, $rows);
    rewind($stream);

    expect(stream_get_contents($stream))->toBe("Date,Clinic,Provider,\"Listing type\",\"Service lines\",Measure,Value,Owner\n2026-03-05,\"'=HYPERLINK(\"\"x\"\")\",,location,'+Cardiology,Calls,3,\n");
});

test('a long export is written a row at a time', function (): void {
    $rows = (static function (): Generator {
        yield ['2026-03-01', 'a', '', 'location', '', 'Calls', 1];

        throw new RuntimeException('read past the first row');
    })();
    $stream = fopen('php://memory', 'w+b') ?: throw new RuntimeException('No stream.');

    expect(static fn () => PerformanceExport::write($stream, ['H'], $rows))->toThrow(RuntimeException::class, 'read past');

    rewind($stream);

    expect(stream_get_contents($stream))->toBe("H\n2026-03-01,a,,location,,Calls,1\n");
});

test('an export with no signed-in user is refused before any row is read', function (): void {
    $thrown = null;

    try {
        app(PerformanceController::class)->export(Request::create('/'), statsReport(statsListings(), []));
    } catch (HttpException $httpException) {
        $thrown = $httpException;
    }

    expect($thrown?->getStatusCode())->toBe(403);
});

test('two listings with a known zero and 12 show a complete total of 12, and a listing never read makes it partial', function (): void {
    $figures = [statsMetric('locations/2', 'CALL_CLICKS', '2026-03-05', 12)];
    $days = PerformanceReport::days('2026-03-01', '2026-03-14');
    $query = statsQuery(compare: false, clinic: 'west');

    $whole = statsReport(statsListings(), $figures, ['locations/1' => $days, 'locations/2' => $days])->build(statsSuper(), $query, $this->now);
    $half = statsReport(statsListings(), $figures, ['locations/2' => $days])->build(statsSuper(), $query, $this->now);

    expect(statsMeasure($whole, 'calls')['total'])->toBe(12)
        ->and($whole['coverage']['current'])->toBe(['from' => '2026-03-01', 'to' => '2026-03-14', 'settledDays' => 13, 'listings' => 2, 'listingsCovered' => 2, 'gapDays' => [], 'complete' => true])
        ->and($whole['coverage']['summary'])->toBe(['This period (2026-03-01 to 2026-03-14): every one of the 2 listings has every settled day.'])
        ->and(statsMeasure($half, 'calls')['total'])->toBe(12)
        ->and($half['coverage']['current']['listingsCovered'])->toBe(1)
        ->and($half['coverage']['current']['complete'])->toBeFalse()
        ->and($half['coverage']['current']['gapDays'])->toBe(PerformanceReport::days('2026-03-01', '2026-03-13'))
        ->and($half['coverage']['summary'])->toBe(['This period (2026-03-01 to 2026-03-14): only 1 of 2 listings have every settled day. Figures are missing, not zero, for 2026-03-01, 2026-03-02, 2026-03-03, 2026-03-04, 2026-03-05 and 8 more days.']);
});

test('days not yet final are left out of the coverage, so a period of only those has nothing to cover', function (): void {
    $report = statsReport(statsListings(), [], [])->build(statsSuper(), statsQuery(from: '2026-03-14', to: '2026-03-20', compare: false), $this->now);

    expect($report['coverage']['current']['settledDays'])->toBe(0)
        ->and($report['coverage']['current']['gapDays'])->toBe([])
        ->and($report['coverage']['current']['complete'])->toBeTrue();
});

test('the change from the previous period is withheld unless both periods are covered in full', function (array $cover, bool $shown): void {
    $listings = [statsListings()[0]];
    $days = array_values(array_filter($cover, is_string(...)));
    $report = statsReport($listings, [statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3)], ['locations/1' => $days])->build(statsSuper(), statsQuery(from: '2026-03-08', to: '2026-03-14'), $this->now);

    expect($report['coverage']['comparable'])->toBe($shown)
        ->and($report['coverage']['previous']['from'] ?? null)->toBe('2026-03-01')
        ->and(in_array('The change from the previous period is not shown, because the two periods are not both covered in full.', $report['coverage']['summary'], true))->toBe(! $shown);
})->with([
    'both covered' => [PerformanceReport::days('2026-03-01', '2026-03-14'), true],
    'the earlier period expired' => [PerformanceReport::days('2026-03-08', '2026-03-14'), false],
    'the recent period missing' => [PerformanceReport::days('2026-03-01', '2026-03-07'), false],
]);

test('a period whose days expired is a gap, and a purged day is not covered again while there is a limit', function (): void {
    $store = new InMemoryMetricStore(new FixedRetention(30));
    $store->cover('locations/1', PerformanceReport::days('2026-03-08', '2026-03-14'), new DateTimeImmutable('2026-03-01'));
    $store->cover('locations/1', PerformanceReport::days('2026-03-01', '2026-03-07'), new DateTimeImmutable('2026-02-01'));
    $store->purge(new DateTimeImmutable('2026-03-10'));

    $build = fn (): array => statsReport([statsListings()[0]], [], [], $store)->build(statsSuper(), statsQuery(from: '2026-03-08', to: '2026-03-14'), $this->now);

    $store->cover('locations/1', PerformanceReport::days('2026-03-01', '2026-03-07'), new DateTimeImmutable('2026-03-11'));

    $previous = $build()['coverage']['previous'];

    expect($previous['gapDays'] ?? null)->toBe(PerformanceReport::days('2026-03-01', '2026-03-07'))
        ->and($build()['coverage']['comparable'])->toBeFalse();
});

test('a listing whose data arrives later completes the period', function (): void {
    $store = new InMemoryMetricStore(new FixedRetention);
    $build = fn (): array => statsReport(statsListings(), [], [], $store)->build(statsSuper(), statsQuery(compare: false, clinic: 'west'), $this->now);

    $store->cover('locations/1', PerformanceReport::days('2026-03-01', '2026-03-14'), new DateTimeImmutable('2026-03-01'));

    expect($build()['coverage']['current']['complete'])->toBeFalse();

    $store->cover('locations/2', PerformanceReport::days('2026-03-01', '2026-03-14'), new DateTimeImmutable('2026-03-15'));

    expect($build()['coverage']['current']['complete'])->toBeTrue();
});

test('a user who sees one of two listings gets the coverage of that one, and the export carries the same sentences', function (): void {
    app()->instance(EntryScope::class, new InMemoryEntryScope(['scoped' => ['east']]));
    $user = statsUser('scoped', 'view performance metrics', 'export performance metrics');
    $cover = ['locations/3' => PerformanceReport::days('2026-03-01', '2026-03-14')];
    $query = 'from=2026-03-01&to=2026-03-14&compare=0';

    $dashboard = statsReport(statsListings(), [], $cover)->build($user, statsQuery(compare: false), $this->now);
    $export = statsExportParts($user, $query, [], $cover);

    expect($dashboard['coverage']['current']['listings'])->toBe(2)
        ->and($dashboard['coverage']['current']['listingsCovered'])->toBe(1)
        ->and($export['notes'])->toBe([...$dashboard['coverage']['summary'], 'Days after 2026-03-13 are not final, so this file leaves them out.'])
        ->and($export['rows'])->toBe([['Date', 'Clinic', 'Provider', 'Listing type', 'Service lines', 'Measure', 'Value', 'Owner']]);
});

test('an export with no rows still says what it covers, and a totals export does too', function (): void {
    $daily = statsExportParts(statsSuper(), 'from=2026-03-01&to=2026-03-14&clinic=west&compare=0', [], ['locations/1' => PerformanceReport::days('2026-03-01', '2026-03-14')]);
    $totals = statsExportParts(statsSuper(), 'from=2026-03-01&to=2026-03-14&rollup=1&compare=0');

    expect($daily['rows'])->toHaveCount(1)
        ->and($daily['notes'][0])->toBe('This period (2026-03-01 to 2026-03-14): only 1 of 2 listings have every settled day. Figures are missing, not zero, for 2026-03-01, 2026-03-02, 2026-03-03, 2026-03-04, 2026-03-05 and 8 more days.')
        ->and($totals['rows'])->toBe([['Date', 'Owner', 'Measure', 'Value']])
        ->and($totals['notes'][0])->toBe('This period (2026-03-01 to 2026-03-14): every one of the 4 listings has every settled day.');
});

test('a coverage sentence is written as text, so a spreadsheet does not run it', function (): void {
    $stream = fopen('php://memory', 'w+b');
    PerformanceExport::notes($stream ?: throw new RuntimeException('No stream.'), ['=1+1']);
    rewind($stream);

    expect(stream_get_contents($stream))->toBe("\nCoverage\n'=1+1\n");
});

it('lists the missing days in date order, whichever listing misses them', function (): void {
    $listings = array_slice(statsListings(), 0, 2);
    $days = PerformanceReport::days('2026-03-01', '2026-03-05');
    $cover = ['locations/1' => array_values(array_diff($days, ['2026-03-04'])), 'locations/2' => array_values(array_diff($days, ['2026-03-02']))];

    $period = statsReport($listings, [], $cover)->build(statsSuper(), statsQuery('2026-03-01', '2026-03-05', false), $this->now)['coverage']['current'];

    expect($period['gapDays'])->toBe(['2026-03-02', '2026-03-04']);
});

it('names the missing days in full up to five, and counts the rest after that', function (int $missing, string $tail): void {
    $listings = array_slice(statsListings(), 0, 1);
    $days = PerformanceReport::days('2026-03-01', '2026-03-09');
    $cover = ['locations/1' => array_slice($days, $missing)];

    $summary = statsReport($listings, [], $cover)->build(statsSuper(), statsQuery('2026-03-01', '2026-03-09', false), $this->now)['coverage']['summary'][0];

    expect($summary)->toBe('This period (2026-03-01 to 2026-03-09): only 0 of 1 listings have every settled day. Figures are missing, not zero, for '.$tail.'.');
})->with([
    'two' => [2, '2026-03-01, 2026-03-02'],
    'five' => [5, '2026-03-01, 2026-03-02, 2026-03-03, 2026-03-04, 2026-03-05'],
    'six' => [6, '2026-03-01, 2026-03-02, 2026-03-03, 2026-03-04, 2026-03-05 and 1 more days'],
]);
