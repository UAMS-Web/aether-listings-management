<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\AllOnTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakePerformance;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\Gateways;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ListingsTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\PerformanceOnlyTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ReviewsOnlyTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\StorageTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\SyncOnTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase;

// The root of Integration boots with both feature switches off; each folder switches on what it tests
pest()->extend(TestCase::class)->in('Integration/*Test.php');
pest()->extend(StorageTestCase::class)->in('Integration/Storage');
pest()->extend(AllOnTestCase::class)->in('Integration/ControlPanel');
pest()->extend(ListingsTestCase::class)->in('Integration/Listings');
pest()->extend(SyncOnTestCase::class)->in('Integration/Sync');
pest()->extend(ReviewsOnlyTestCase::class)->in('Integration/ReviewsOnly');
pest()->extend(PerformanceOnlyTestCase::class)->in('Integration/PerformanceOnly');

/** Bind what a site supplies for reading from Google. */
function bindGoogleForTest(): void
{
    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    app()->instance(Transport::class, new FakeTransport);
    app()->instance(ReviewListingLookup::class, new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return null;
        }
    });
}

function metricSync(): MetricSync
{
    return app(MetricSync::class);
}

/**
 * @param  array<string, bool>  $options
 */
function syncMetrics(array $options = [], int $exit = 0): string
{
    expect(Artisan::call('listings-management:sync-metrics', $options))->toBe($exit);

    return Artisan::output();
}

/**
 * The stored figures of a metric, day => value.
 *
 * @return array<string, int>
 */
function figures(string $metric = 'CALL_CLICKS', string $listing = 'locations/1'): array
{
    $figures = [];

    foreach (app(MetricStore::class)->between($listing, $metric, '2000-01-01', '2100-01-01') as $row) {
        $figures[$row->date] = $row->value;
    }

    return $figures;
}

/**
 * Set a site up to read metrics from a fake Google, on a fixed day.
 */
function bootMetricSync(): FakePerformance
{
    Artisan::call('migrate');
    Date::setTestNow('2026-03-10 12:00:00');

    $google = new FakePerformance;

    config()->set('aether-listings-management.credentials', ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']);
    config()->set('aether-listings-management.silos', ['uams' => ['accounts' => ['provider' => 'accounts/1', 'location' => '']]]);
    // The limit has tests of its own below
    config()->set('aether-listings-management.retention.enabled', false);

    app()->instance(Transport::class, $google->transport);
    app()->bind(ReviewListingLookup::class, static fn (): ReviewListingLookup => new class implements ReviewListingLookup
    {
        public function entriesFor(string $location): ?array
        {
            return str_ends_with($location, '/9') ? null : ['locationEntryId' => 'entry-1', 'providerEntryId' => null];
        }
    });
    app()->bind(PerformanceGateway::class, static fn (): PerformanceGateway => new PerformanceGateway(app(Client::class), (new Gateways)->budget()));

    return $google;
}
