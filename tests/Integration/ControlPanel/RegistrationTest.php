<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\CP\Navigation\NavItem;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use Statamic\Facades\Addon;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ActivityController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\PerformanceController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ReviewsController;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\SettingsController;
use UAMSWeb\Aether\People\ListingsManagement\Listings\DispatchListingSync;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;

/**
 * Everything the add-on registers with every feature on.
 *
 * This file runs early on purpose: a mutation run stops at the first failing test, and the
 * registrations would otherwise be caught only near the end of the suite.
 *
 * @command  vendor/bin/pest tests/Integration/ControlPanel/RegistrationTest.php
 */
covers(ServiceProvider::class);

it('lists every page in the navigation, each behind its permission', function (): void {
    Nav::swap($nav = new Navigation);
    new ServiceProvider(app())->bootAddon();
    $registered = static fn (string $property): array => Values::arr(new ReflectionProperty($nav, $property)->getValue($nav));

    foreach ($registered('extensions') as $extend) {
        if ($extend instanceof Closure) {
            $extend($nav);
        }
    }

    $listed = [];

    foreach ($registered('items') as $item) {
        if ($item instanceof NavItem) {
            $listed[Values::str($item->display())] = [$item->section(), $item->url(), $item->icon(), data_get($item->authorization(), 'ability')];
        }
    }

    expect($listed)->toMatchArray([
        'Listing sync' => ['Tools', Values::str(cp_route('listings-management.settings')), 'sync', 'manage listing sync'],
        'Listing sync log' => ['Tools', Values::str(cp_route('listings-management.activity')), 'sync', 'manage listing sync'],
        'Listing reviews' => ['Tools', Values::str(cp_route('listings-management.reviews')), 'mail', 'view reviews'],
        'Listing statistics' => ['Tools', Values::str(cp_route('listings-management.performance')), 'charts', 'view performance metrics'],
    ]);
});

it('routes every page and action to its controller, behind its permission', function (string $name, string $permission, string $controller, string $method): void {
    $route = Route::getRoutes()->getByName('statamic.cp.listings-management.'.$name);

    expect($route?->gatherMiddleware())->toContain('can:'.$permission)
        ->and($route?->getActionName())->toBe($controller.'@'.$method);
})->with([
    ['settings', 'manage listing sync', SettingsController::class, 'edit'],
    ['settings.update', 'manage listing sync', SettingsController::class, 'update'],
    ['queue-all', 'manage listing sync', SettingsController::class, 'queueAll'],
    ['activity', 'manage listing sync', ActivityController::class, 'index'],
    ['reviews', 'view reviews', ReviewsController::class, 'index'],
    ['reviews.reply', 'view reviews', ReviewsController::class, 'reply'],
    ['reviews.delete-reply', 'view reviews', ReviewsController::class, 'deleteReply'],
    ['reviews.acknowledge', 'view reviews', ReviewsController::class, 'acknowledge'],
    ['reviews.flag', 'view reviews', ReviewsController::class, 'flag'],
    ['performance', 'view performance metrics', PerformanceController::class, 'index'],
    ['performance.export', 'export performance metrics', PerformanceController::class, 'export'],
]);

it('registers the commands, the schedule, the permissions and the sync listener', function (): void {
    expect(array_keys(Artisan::all()))->toContain(
        'statamic:listings-management:sync',
        'listings-management:purge',
        'listings-management:sync-metrics',
        'listings-management:import-reviews',
        'listings-management:sweep-reviews',
    );

    $scheduled = collect(app(Schedule::class)->events());
    $event = static fn (string $command): ?ScheduledEvent => $scheduled->first(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, $command));
    $purge = $event('listings-management:purge');

    expect($purge?->expression)->toBe('0 * * * *')
        ->and($purge?->expiresAt)->toBe(55)
        ->and($purge?->filtersPass(app()))->toBeTrue()
        ->and($event('listings-management:sweep-reviews')?->expiresAt)->toBe(55)
        ->and($event('listings-management:sync-metrics')?->expression)->toBe('0 6 * * *');

    expect(Addon::get('uams-web/aether-listings-management')->hasSettingsBlueprint())->toBeTrue();

    Permission::boot();

    expect(Permission::all()->keys()->all())->toContain('manage listing sync', 'view reviews', 'view performance metrics');

    foreach ([EntrySaved::class, EntryScheduleReached::class] as $name) {
        expect(Event::getRawListeners()[$name] ?? [])->toContain(DispatchListingSync::class);
    }
});
