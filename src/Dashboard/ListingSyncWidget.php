<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Dashboard;

use Statamic\Facades\User;
use Statamic\Widgets\VueComponent;
use Statamic\Widgets\Widget;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncOverview;

/**
 * The `listing_sync` dashboard widget: the sync's status, quota, queue and
 * recent outcomes, behind the permission of the pages it links to.
 *
 * It sits outside `Widgets`, which Statamic registers whatever the sync's switch says.
 */
final class ListingSyncWidget extends Widget
{
    /**
     * Null for a user without the permission, which leaves the widget off the dashboard.
     */
    #[\Override]
    public function component(): ?VueComponent
    {
        if (User::current()?->can(Permissions::MANAGE_SYNC) !== true) {
            return null;
        }

        return VueComponent::render('listings-management-sync-widget', [
            ...app(SyncOverview::class)->data(),
            'settingsUrl' => cp_route('listings-management.settings'),
            'logUrl' => cp_route('listings-management.activity'),
        ]);
    }
}
