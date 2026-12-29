<?php

declare(strict_types=1);

use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Addons\SettingsRepository;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionSettings;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\FakeSettingsRepository;

/**
 * The retention settings saved through the Control Panel's add-on settings page.
 *
 * @command  vendor/bin/pest tests/Integration/Storage/RetentionSettingsPageTest.php
 */
/**
 * The address of the add-on's settings page, to read or to save.
 *
 * @param  string  $action  `edit` or `update`.
 */
function settingsUrl(string $action): string
{
    return Values::str(cp_route("addons.settings.{$action}", 'aether-listings-management'));
}

beforeEach(function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository);

    // A super user held in memory, so nothing is written for it
    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $user->id('retention-admin');
    $user->email('admin@example.com');
    $user->makeSuper();

    $this->actingAs($user);
});

it('shows the settings page', function (): void {
    $this->get(settingsUrl('edit'))
        ->assertOk()
        ->assertSee('limit_retention')
        ->assertSee('retention_days');
});

it('states on the page what the 30-day default rests on', function (): void {
    $this->get(settingsUrl('edit'))
        ->assertOk()
        ->assertSee('rests on the content-storage text of the Google Business Profile API policies', false);
});

it('applies the limit saved on the page', function (array $submitted, ?int $days): void {
    $this->patchJson(settingsUrl('update'), $submitted)->assertOk();

    expect((new RetentionSettings)->days())->toBe($days);
})->with([
    'a longer window' => [['limit_retention' => true, 'retention_days' => 90], 90],
    'the limit off' => [['limit_retention' => false], null],
]);

it('refuses a day count under one', function (): void {
    $this->patchJson(settingsUrl('update'), ['limit_retention' => true, 'retention_days' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('retention_days');
});

/**
 * Sign in a user who is no super user and holds only these permissions, from a
 * role held in memory.
 *
 * @param  string  ...$permissions  The permissions.
 */
function actingWith(string ...$permissions): void
{
    $role = Role::make();

    if (! $role instanceof FileRole) {
        throw new RuntimeException('The test application does not keep its roles in files.');
    }

    $role->handle('limited');
    $role->permissions(['access cp', ...$permissions]);
    Role::shouldReceive('find')->andReturn($role);

    $user = User::make();

    if (! $user instanceof FileUser) {
        throw new RuntimeException('The test application does not keep its users in files.');
    }

    $user->id('limited-user');
    $user->email('limited@example.com');
    $user->assignRole('limited');

    test()->actingAs($user);
}

it('refuses someone without an add-on administration permission, and keeps the limit', function (): void {
    app()->instance(SettingsRepository::class, new FakeSettingsRepository(['retention_days' => 7]));
    actingWith('view entries', 'edit entries');

    $this->getJson(settingsUrl('edit'))->assertForbidden();
    $this->patchJson(settingsUrl('update'), ['limit_retention' => false])->assertForbidden();

    expect((new RetentionSettings)->days())->toBe(7);
});

it('lets the holder of an add-on administration permission save the limit', function (string $permission): void {
    actingWith($permission);

    $this->patchJson(settingsUrl('update'), ['limit_retention' => true, 'retention_days' => 90])->assertOk();

    expect((new RetentionSettings)->days())->toBe(90);
})->with([
    'this add-on settings' => ['edit uams-web/aether-listings-management settings'],
    'all add-ons' => ['configure addons'],
]);
