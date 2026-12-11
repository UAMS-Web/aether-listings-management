<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Permission;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\Import\ReviewImport;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;

/**
 * Only the review switch on: only the review storage exists.
 *
 * @command  vendor/bin/pest tests/Integration/ReviewsOnly/ReviewsOnlyTest.php
 */
it('creates and purges only the review storage', function (): void {
    Artisan::call('migrate');

    expect(Schema::hasTable('listings_review_versions'))->toBeTrue()
        ->and(Schema::hasTable('listings_purged_copies'))->toBeTrue()
        ->and(Schema::hasTable('listings_daily_metrics'))->toBeFalse()
        ->and(app()->bound(ReviewStore::class))->toBeTrue()
        ->and(app()->bound(MetricStore::class))->toBeFalse();

    expect(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain('Review versions purged: 0')->not->toContain('Daily metrics purged: 0');
});

it('registers the review permissions and no statistics ones', function (): void {
    Permission::boot();

    expect(Permission::all()->keys()->all())->toContain('view reviews')->not->toContain('view performance metrics', 'export performance metrics');
});

it('builds the review import with a client kept for the process', function (): void {
    bindGoogleForTest();

    // Builds only where everything it takes is bound
    app(ReviewImport::class);

    expect(app(Client::class))->toBe(app(Client::class))
        ->and(app(ReviewsGateway::class))->toBe(app(ReviewsGateway::class));
});
