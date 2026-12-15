<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Closure;
use Illuminate\Support\Collection;
use ReflectionProperty;
use RuntimeException;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\CP\Navigation\NavItem;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase as BaseTestCase;

/**
 * A Control Panel user holding only the permissions a test names, and the navigation the add-on builds for one.
 */
final class SignedIn
{
    /**
     * Sign in a user whose only permissions are these, from a role held in memory.
     *
     * @param  BaseTestCase  $test  The test signing the user in.
     */
    public static function as(object $test, string ...$permissions): void
    {
        $role = Role::make();
        $user = User::make();

        if (! $role instanceof FileRole || ! $user instanceof FileUser) {
            throw new RuntimeException('The test application does not keep its roles and users in files.');
        }

        $role->handle('nav-editor');
        $role->permissions(['access cp', ...$permissions]);
        Role::shouldReceive('find')->andReturn($role);
        $user->id('nav-editor');
        $user->email('editor@example.com');
        $user->assignRole('nav-editor');

        $test->actingAs($user);
    }

    /**
     * The top-level Tools items the add-on builds for the signed-in user, each with its children.
     *
     * @return array<string, array{section: string, url: string, icon: ?string, children: list<array{string, string, ?string, ?string}>}>
     */
    public static function navigation(): array
    {
        // The real navigation in place of the test case's mock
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
            if (! $item instanceof NavItem || $item->isChild()) {
                continue;
            }

            $children = [];

            foreach ($item->children() instanceof Collection ? $item->children()->all() : [] as $child) {
                if ($child instanceof NavItem) {
                    $children[] = [Values::str($child->display()), Values::str($child->url()), self::text($child->icon()), self::text(data_get($child->authorization(), 'ability'))];
                }
            }

            $listed[Values::str($item->display())] = ['section' => Values::str($item->section()), 'url' => Values::str($item->url()), 'icon' => self::text($item->icon()), 'children' => $children];
        }

        return $listed;
    }

    /**
     * A value Statamic hands back untyped, as text, or null where there is none.
     */
    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
