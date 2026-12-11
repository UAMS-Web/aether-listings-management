<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statamic\Contracts\Addons\SettingsRepository;
use Statamic\Facades\Addon;
use Statamic\Facades\Permission;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DailyMetric;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseMetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\DatabaseReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\MetricStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeSettingsRepository;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FixedRetention;

/**
 * With both switches off, the default, the add-on registers none of the storage,
 * only the purge for data stored while one was on.
 *
 * @command  vendor/bin/pest tests/Integration/StorageSwitchedOffTest.php
 */
it('creates no table, store or settings page for storage', function (): void {
    config()->set('database.default', 'testing');
    Artisan::call('migrate');

    expect(Schema::hasTable('listings_review_versions'))->toBeFalse()
        ->and(Schema::hasTable('listings_daily_metrics'))->toBeFalse()
        ->and(Schema::hasTable('listings_purged_copies'))->toBeFalse()
        ->and(app()->bound(ReviewStore::class))->toBeFalse()
        ->and(app()->bound(MetricStore::class))->toBeFalse()
        ->and(Artisan::all())->not->toHaveKey('listings-management:import-reviews')
        ->and(Artisan::all())->not->toHaveKey('listings-management:sync-metrics')
        ->and(Addon::get('uams-web/aether-listings-management')->hasSettingsBlueprint())->toBeFalse();
});

/**
 * The scheduled purge, as the host's scheduler sees it.
 */
function scheduledPurge(): Event
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains((string) $event->command, 'listings-management:purge')) {
            return $event;
        }
    }

    throw new RuntimeException('The purge is not scheduled.');
}

it('skips the scheduled purge on a host that never stored anything', function (): void {
    config()->set('database.default', 'testing');

    expect(scheduledPurge()->filtersPass(app()))->toBeFalse();
});

it('skips the scheduled purge on a host with no database it can reach, and logs it once a day', function (string $connection): void {
    Exceptions::fake();
    config()->set('database.connections.missing', ['driver' => 'sqlite', 'database' => __DIR__.'/no-such-database.sqlite']);
    config()->set('database.default', $connection);

    expect(scheduledPurge()->filtersPass(app()))->toBeFalse()
        ->and(scheduledPurge()->filtersPass(app()))->toBeFalse();
    Exceptions::assertReportedCount(1);

    $this->travel(25)->hours();

    expect(scheduledPurge()->filtersPass(app()))->toBeFalse();
    Exceptions::assertReportedCount(2);
})->with([
    'a database that cannot be opened' => ['missing'],
    'a connection that is not configured' => ['unconfigured'],
]);

it('still expires what was stored before the switches were turned off, by the saved limit', function (string $migrations, string $label, Closure $save): void {
    config()->set('database.default', 'testing');
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['retention_days' => 7]));

    foreach (['shared', $migrations] as $folder) {
        Artisan::call('migrate', ['--path' => dirname(__DIR__, 2).'/database/migrations/'.$folder, '--realpath' => true]);
    }

    $save(new DateTimeImmutable('-8 days'));

    expect(scheduledPurge()->filtersPass(app()))->toBeTrue()
        ->and(Artisan::call('listings-management:purge'))->toBe(0)
        ->and(Artisan::output())->toContain($label.' purged: 1');
})->with([
    'reviews' => ['reviews', 'Review versions', function (DateTimeImmutable $at): void {
        new DatabaseReviewStore(new FixedRetention)->save(new StoredReview('locations/1', 'r1', 5, $at, $at), $at);
    }],
    'performance' => ['performance', 'Daily metrics', function (DateTimeImmutable $at): void {
        new DatabaseMetricStore(new FixedRetention)->save(new DailyMetric('locations/1', 'CALL_CLICKS', '2026-01-01', 1), $at);
    }],
]);

it('registers no permission', function (): void {
    Permission::boot();

    expect(Permission::all()->keys()->all())->not->toContain('view reviews', 'view performance metrics', 'export performance metrics');
});
