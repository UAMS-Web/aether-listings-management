<?php

declare(strict_types=1);

use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Addon;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */
it('adds no listing sync page or permission with the sync switched off', function (): void {
    // The routes are not asserted: Statamic keeps pushed CP routes in a static list that
    // outlives the application, so another file's switched-on application leaves them here
    Permission::boot();

    expect(Permission::all()->keys()->all())->not->toContain('manage listing sync');
});

it('keeps a dashboard that lists the sync widget loading with the sync switched off', function (): void {
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $user->email('super@example.com');
    $user->makeSuper();
    $this->actingAs($user);
    config()->set('statamic.cp.widgets', [['type' => 'listing_sync']]);

    $this->get(Values::str(cp_route('index')).'/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.widgets', []);
});

it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-listings-management');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-listings-management-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/aether-listings-management.php')])
        ->and(array_values($paths))->toBe([config_path('aether-listings-management.php')]);
});

it('merges its config file into the application config under its own key', function (): void {
    // Read the array the add-on's config file returns
    $file = require __DIR__.'/../../config/aether-listings-management.php';

    // The test case names a state directory of its own for each test
    config()->set('aether-listings-management.state_path');

    // Expect the booted application to hold that array under the add-on's key
    expect(config('aether-listings-management'))->toBe($file);
});
