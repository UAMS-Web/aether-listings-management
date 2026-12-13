<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Statamic\Facades\Permission;

/**
 * The permissions a role can be given. None is granted to any role on install.
 */
final class Permissions
{
    /** Opens the listing sync's settings and activity log. */
    public const string MANAGE_SYNC = 'manage listing sync';

    /**
     * The review permissions and their labels, `view reviews` first and the seven it nests after it.
     *
     * @return array<string, string>
     */
    public static function review(): array
    {
        return [
            'view reviews' => 'View reviews',
            'create review replies' => 'Write draft replies',
            'approve review replies' => 'Approve replies',
            'send review replies' => 'Send replies to Google',
            'acknowledge reviews' => 'Mark reviews as acknowledged',
            'flag reviews as needing a reply' => 'Flag reviews as needing a reply',
            'manage review reply templates' => 'Manage reply templates',
            'assign reviews' => 'Assign reviews and approvals',
        ];
    }

    /**
     * Add the listing sync's permission to the role editor, in the same group.
     */
    public static function registerSync(): void
    {
        Permission::extend(static function (): void {
            Permission::group('listings_management', 'Google Business Profile', static function (): void {
                Permission::register(self::MANAGE_SYNC)->label('Manage the listing sync and read its log');
            });
        });
    }

    /**
     * Add the permissions of the switched-on features to the role editor, in one group.
     *
     * @param  bool  $reviews  Whether review storage is on.
     * @param  bool  $performance  Whether metric storage is on.
     */
    public static function register(bool $reviews, bool $performance): void
    {
        Permission::extend(static function () use ($reviews, $performance): void {
            Permission::group('listings_management', 'Google Business Profile', static function () use ($reviews, $performance): void {
                if ($reviews) {
                    $labels = self::review();
                    $actions = array_slice($labels, 1);

                    // Nested, so the role editor offers each only with `view reviews`
                    Permission::register('view reviews')->label($labels['view reviews'])->children(array_map(
                        static fn (string $name, string $label) => Permission::make($name)->label($label),
                        array_keys($actions),
                        $actions,
                    ));
                }

                // Beside the review permissions, so statistics can be granted without review text
                if ($performance) {
                    Permission::register('view performance metrics')->label('View listing statistics');
                    Permission::register('export performance metrics')->label('Export listing statistics');
                }
            });
        });
    }
}
