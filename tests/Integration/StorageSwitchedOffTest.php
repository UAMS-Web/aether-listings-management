<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Addon;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;

/**
 * With both switches off, the default, the add-on registers none of the storage.
 *
 * @command  vendor/bin/pest tests/Integration/StorageSwitchedOffTest.php
 */
it('creates and registers nothing for storage', function (): void {
    config()->set('database.default', 'testing');
    Artisan::call('migrate');

    expect(Schema::hasTable('listings_review_versions'))->toBeFalse()
        ->and(Schema::hasTable('listings_daily_metrics'))->toBeFalse()
        ->and(Schema::hasTable('listings_purged_copies'))->toBeFalse()
        ->and(app()->bound(ReviewStore::class))->toBeFalse()
        ->and(app()->bound(MetricStore::class))->toBeFalse()
        ->and(app()->bound(RetentionPolicy::class))->toBeFalse()
        ->and(Artisan::all())->not->toHaveKey('listings-management:purge')
        ->and(Addon::get('uams-web/aether-listings-management')->hasSettingsBlueprint())->toBeFalse();
});
