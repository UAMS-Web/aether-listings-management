<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\ControlPanel\Screens;
use UAMSWeb\Aether\People\ListingsManagement\Http\Controllers\ListingsManagementController;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\SignedIn;

/**
 * The Listings Management item in Tools, and the landing screen it opens, with every feature switched on.
 *
 * @command  vendor/bin/pest tests/Integration/ControlPanel/NavigationTest.php
 */
covers(Screens::class, ListingsManagementController::class, ServiceProvider::class);

/**
 * The address of one of the add-on's Control Panel routes.
 */
function screenUrl(string $name): string
{
    return Values::str(cp_route('listings-management.'.$name));
}

/**
 * The properties the landing screen was given.
 *
 * @return list<array<mixed>>
 */
function landingScreens(): array
{
    $page = Values::arr(test()->get(screenUrl('index'), ['X-Inertia' => 'true'])->assertOk()->json());

    expect($page['component'] ?? null)->toBe('listings-management::Landing');

    return array_values(array_map(Values::arr(...), Values::arr(Values::arr($page['props'] ?? null)['screens'] ?? null)));
}

it('lists one Listings Management item, with the four screens as its children, for a user who may open all of them', function (): void {
    SignedIn::as($this, 'manage listing sync', 'view reviews', 'view performance metrics');

    expect(SignedIn::navigation())->toBe([
        'Listings Management' => [
            'section' => 'Tools',
            'url' => screenUrl('index'),
            'icon' => 'map-search',
            'children' => [
                ['Listings Sync', screenUrl('settings'), 'sync', 'manage listing sync'],
                ['Listings Sync Log', screenUrl('activity'), 'file-content-list', 'manage listing sync'],
                ['Listings Reviews', screenUrl('reviews'), 'mail', 'view reviews'],
                ['Listings Statistics', screenUrl('performance'), 'chart-monitoring-indicator', 'view performance metrics'],
            ],
        ],
    ]);
});

it('lists only the screens a user holds the permission for', function (string $permission, array $titles): void {
    SignedIn::as($this, $permission);

    $listed = SignedIn::navigation();

    expect(array_keys($listed))->toBe(['Listings Management'])
        ->and(array_column($listed['Listings Management']['children'], 0))->toBe($titles);
})->with([
    'sync' => ['manage listing sync', ['Listings Sync', 'Listings Sync Log']],
    'reviews' => ['view reviews', ['Listings Reviews']],
    'statistics' => ['view performance metrics', ['Listings Statistics']],
]);

it('lists nothing for a user who may open none of the screens', function (): void {
    SignedIn::as($this);

    expect(SignedIn::navigation())->toBe([]);
});

it('lists nothing when no one is signed in', function (): void {
    expect(SignedIn::navigation())->toBe([]);
});

it('opens a landing screen that lists each screen the user may open, once, with its icon and description', function (): void {
    SignedIn::as($this, 'manage listing sync', 'view performance metrics');

    expect(landingScreens())->toBe([
        ['title' => 'Listings Sync', 'description' => 'Choose how each silo syncs, and queue a run.', 'icon' => 'sync', 'url' => screenUrl('settings')],
        ['title' => 'Listings Sync Log', 'description' => 'What each run did, and the listings that need attention.', 'icon' => 'file-content-list', 'url' => screenUrl('activity')],
        ['title' => 'Listings Statistics', 'description' => 'Impressions and actions for your listings.', 'icon' => 'chart-monitoring-indicator', 'url' => screenUrl('performance')],
    ]);
});

it('describes every screen on the landing screen for a user who may open all of them', function (): void {
    SignedIn::as($this, 'manage listing sync', 'view reviews', 'view performance metrics');

    expect(array_column(landingScreens(), 'description', 'title'))->toBe([
        'Listings Sync' => 'Choose how each silo syncs, and queue a run.',
        'Listings Sync Log' => 'What each run did, and the listings that need attention.',
        'Listings Reviews' => 'Read, assign and reply to the reviews of your listings.',
        'Listings Statistics' => 'Impressions and actions for your listings.',
    ]);
});

it('refuses the landing screen to a user who may open none of the screens', function (): void {
    SignedIn::as($this);

    $this->get(screenUrl('index'), ['X-Inertia' => 'true'])->assertForbidden();
});
