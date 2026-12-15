<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ControlPanel;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;

/**
 * The add-on's Control Panel screens, in the order the navigation and the landing screen list them.
 *
 * A screen belongs to a user who holds the permission it asks for, and exists only where its feature is
 * switched on, which is where its route is registered.
 */
final class Screens
{
    /** The navigation item the screens sit under, and the landing screen's title. */
    public const string TITLE = 'Listings Management';

    /** The navigation item's icon. */
    public const string ICON = 'map-search';

    /**
     * Each screen by the name of its route: `title` and `description` as the navigation and the landing
     * screen show them, its `icon` and the `permission` it asks for.
     *
     * @var array<string, array{title: string, description: string, icon: string, permission: string}>
     */
    private const array ALL = [
        'settings' => ['title' => 'Listings Sync', 'description' => 'Choose how each silo syncs, and queue a run.', 'icon' => 'sync', 'permission' => Permissions::MANAGE_SYNC],
        'activity' => ['title' => 'Listings Sync Log', 'description' => 'What each run did, and the listings that need attention.', 'icon' => 'file-content-list', 'permission' => Permissions::MANAGE_SYNC],
        'reviews' => ['title' => 'Listings Reviews', 'description' => 'Read, assign and reply to the reviews of your listings.', 'icon' => 'mail', 'permission' => 'view reviews'],
        'performance' => ['title' => 'Listings Statistics', 'description' => 'Impressions and actions for your listings.', 'icon' => 'chart-monitoring-indicator', 'permission' => 'view performance metrics'],
    ];

    /**
     * The screens a user may open, each with the route that serves it.
     *
     * @param  ?Authenticatable  $user  The signed-in user, or null for none.
     * @return list<array{route: string, title: string, description: string, icon: string, permission: string}>
     */
    public static function for(?Authenticatable $user): array
    {
        $screens = [];

        foreach (self::ALL as $route => $screen) {
            if ($user instanceof Authorizable && $user->can($screen['permission']) && Route::has('statamic.cp.listings-management.'.$route)) {
                $screens[] = ['route' => 'listings-management.'.$route] + $screen;
            }
        }

        return $screens;
    }
}
