<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Permission;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\PerformanceGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Transport;
use UAMSWeb\Aether\People\ListingsManagement\Import\SyncedListings;
use UAMSWeb\Aether\People\ListingsManagement\Performance\MetricSync;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeTransport;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;

/**
 * Only the performance switch on: only the metric storage exists.
 *
 * @command  vendor/bin/pest tests/Integration/PerformanceOnly/PerformanceOnlyTest.php
 */
it('creates and purges only the metric storage', function (): void {
    Artisan::call('migrate');

    expect(Schema::hasTable('listings_daily_metrics'))->toBeTrue()
        ->and(Schema::hasTable('listings_purged_copies'))->toBeTrue()
        ->and(Schema::hasTable('listings_review_versions'))->toBeFalse()
        ->and(app()->bound(MetricStore::class))->toBeTrue()
        ->and(app()->bound(ReviewStore::class))->toBeFalse();

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Daily metrics purged: 0')->not->toContain('Review versions purged: 0');
});

it('still purges the reviews stored before their switch was turned off', function (): void {
    Artisan::call('migrate');
    Artisan::call('migrate', ['--path' => dirname(__DIR__, 3).'/database/migrations/reviews', '--realpath' => true]);
    new DatabaseReviewStore(new FixedRetention)->save(
        new StoredReview('locations/1', 'r1', 5, new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2020-01-01')),
        new DateTimeImmutable('2020-01-01'),
    );

    expect(app()->bound(ReviewStore::class))->toBeFalse()
        ->and(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Review versions purged: 1');
});

it('registers the statistics permissions and no review ones', function (): void {
    Permission::boot();

    expect(Permission::all()->keys()->all())->toContain('view performance metrics', 'export performance metrics')->not->toContain('view reviews', 'send review replies');
});

it('builds the metrics run with a gateway kept for the process', function (): void {
    bindGoogleForTest();

    // Builds only where everything it takes is bound
    app(MetricSync::class);

    expect(app(PerformanceGateway::class))->toBe(app(PerformanceGateway::class))
        ->and(app(Client::class))->toBe(app(Client::class))
        ->and(Artisan::all())->toHaveKey('listings-management:sync-metrics');
});

it('reads the configured metric accounts even if the host binds different sync silos', function (): void {
    bindGoogleForTest();
    $google = new FakeTransport;
    app()->instance(Transport::class, $google);
    config()->set('aether-listings-management.silos', [
        'uams' => ['accounts' => ['location' => 'accounts/7']],
    ]);
    app()->instance(Silos::class, Silos::fromConfig([
        'other' => ['accounts' => ['location' => 'accounts/8']],
    ], [], false));

    expect(app(SyncedListings::class)->all())->toBe([
        'listings' => [], 'unmatched' => 0, 'refused' => [],
    ]);
    $requests = $google->apiRequests();
    expect($requests)->toHaveCount(1)
        ->and(parse_url($requests[0]['url'], PHP_URL_PATH))->toBe('/v1/accounts/7/locations')
        ->and($requests[0]['method'])->toBe('GET');
})->covers(ServiceProvider::class);
