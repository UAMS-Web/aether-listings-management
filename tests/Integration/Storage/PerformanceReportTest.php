<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\InMemoryEntryScope;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\PerformanceController;
use UAMSWeb\Aether\People\ListingsManagement\Performance\EntryListingDirectory;
use UAMSWeb\Aether\People\ListingsManagement\Performance\ListingDirectory;
use UAMSWeb\Aether\People\ListingsManagement\Performance\ListingInfo;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceQuery;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceReport;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\InMemoryMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingContent;

/**
 * The statistics dashboard's report, query, listing directory and page.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/PerformanceReportTest.php
 */
covers(PerformanceReport::class, PerformanceQuery::class, ListingInfo::class, EntryListingDirectory::class, PerformanceController::class);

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
 */
function statsReport(array $listings, array $figures): PerformanceReport
{
    $store = new InMemoryMetricStore(new FixedRetention);

    foreach ($figures as $figure) {
        $store->save($figure, new DateTimeImmutable('2026-03-01'));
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
        statsMetric('locations/1', 'CALL_CLICKS', '2026-03-05', 3),
        statsMetric('locations/1', 'CALL_CLICKS', '2026-02-20', 4),
        statsMetric('locations/1', 'WEBSITE_CLICKS', '2026-03-05', 2),
        statsMetric('locations/1', 'BUSINESS_DIRECTION_REQUESTS', '2026-03-06', 7),
        statsMetric('locations/1', 'BUSINESS_BOOKINGS', '2026-03-07', 9),
        // Outside both periods
        statsMetric('locations/1', 'CALL_CLICKS', '2026-02-14', 100),
    ])->build(statsSuper(), statsQuery(), $this->now);

    $impressions = statsMeasure($report, 'impressions');
    $calls = statsMeasure($report, 'calls');

    expect($impressions['total'])->toBe(16)
        ->and($impressions['previousTotal'])->toBe(0)
        ->and(array_column($impressions['series'], 'date')[0])->toBe('2026-03-01')
        ->and($impressions['series'][1])->toBe(['date' => '2026-03-02', 'value' => 16])
        ->and(count($impressions['series']))->toBe(14)
        ->and(count($impressions['previous']))->toBe(14)
        ->and($impressions['previous'][0]['date'])->toBe('2026-02-15')
        ->and($calls['total'])->toBe(3)
        ->and($calls['previousTotal'])->toBe(4)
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
        ['2026-03-03', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Listing impressions', 11],
        ['2026-03-03', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Calls', 1],
        ['2026-03-04', 'West Clinic', 'Ann Lee', 'provider', 'Cardiology', 'Calls', 2],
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
        ->and($read(['compare' => '1'])->compare)->toBeTrue();
});

test('a range longer than two years is cut to its latest days', function (): void {
    $today = new DateTimeImmutable('2026-03-20 12:00:00', new DateTimeZone('UTC'));
    $query = PerformanceQuery::fromRequest(Request::create('/', 'GET', ['from' => '2020-01-01', 'to' => '2026-03-01']), $today);

    expect($query->to)->toBe('2026-03-01')
        ->and(count(PerformanceReport::days($query->from, $query->to)))->toBe(PerformanceQuery::MOST_DAYS);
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

test('a listing is called by its provider and clinic, or the clinic alone', function (): void {
    expect(statsListings()[1]->label())->toBe('Ann Lee at West Clinic')
        ->and(statsListings()[0]->label())->toBe('West Clinic')
        ->and(statsListings()[1]->isProvider())->toBeTrue()
        ->and(statsListings()[0]->isProvider())->toBeFalse();
});

test('the directory names each listing and its service lines from the entries it belongs to', function (): void {
    ListingContent::site();
    ListingContent::entry('clinical_locations', 'west', ['title' => 'West Clinic', 'service_line' => ['oncology', 'heart-care']]);
    ListingContent::entry('people', 'ann', ['title' => 'Ann Lee', 'service_line' => 'clinical_locations-cardiology-entry']);
    ListingContent::entry('clinical_locations', 'cardiology-entry', ['title' => 'Cardiology']);
    MetricSyncRecord::query()->create(['account' => 'accounts/1', 'listing' => 'locations/1', 'status' => 'done', 'read_through' => '2026-03-10', 'location_entry_id' => 'clinical_locations-west', 'provider_entry_id' => null]);
    MetricSyncRecord::query()->create(['account' => 'accounts/2', 'listing' => 'locations/2', 'status' => 'pending', 'location_entry_id' => 'clinical_locations-west', 'provider_entry_id' => 'people-ann']);
    MetricSyncRecord::query()->create(['account' => 'accounts/2', 'listing' => 'locations/3', 'status' => 'pending']);

    $listings = app(EntryListingDirectory::class)->listings();

    expect($listings)->toHaveCount(3)
        ->and($listings[0])->toEqual(new ListingInfo('locations/1', 'clinical_locations-west', null, 'West Clinic', null, ['Oncology', 'Heart Care'], '2026-03-10'))
        ->and($listings[1])->toEqual(new ListingInfo('locations/2', 'clinical_locations-west', 'people-ann', 'West Clinic', 'Ann Lee', ['Cardiology'], null))
        ->and($listings[2])->toEqual(new ListingInfo('locations/3', null, null, 'locations/3', null, [], null));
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
