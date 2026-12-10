<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Statamic\Facades\Permission;

/**
 * The permissions a role can be given. None is granted to any role on install.
 */
final class Permissions
{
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
                    // Nested, so the role editor offers each only with `view reviews`
                    Permission::register('view reviews')->label('View reviews')->children([
                        Permission::make('create review replies')->label('Write draft replies'),
                        Permission::make('approve review replies')->label('Approve replies'),
                        Permission::make('send review replies')->label('Send replies to Google'),
                        Permission::make('acknowledge reviews')->label('Mark reviews as acknowledged'),
                        Permission::make('flag reviews as needing a reply')->label('Flag reviews as needing a reply'),
                        Permission::make('manage review reply templates')->label('Manage reply templates'),
                    ]);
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
