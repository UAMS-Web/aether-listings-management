<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Dashboard;

use Illuminate\Support\Facades\Gate;
use Statamic\Widgets\VueComponent;
use Statamic\Widgets\Widget;
use UAMSWeb\Aether\People\ListingsManagement\Access\Permissions;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncOverview;

/**
 * The `listing_sync` dashboard widget: the sync's status, quota, queue and
 * recent outcomes, behind the permission of the pages it links to.
 *
 * It is registered whatever the sync's switch says, and shows nothing while the sync is off.
 */
final class ListingSyncWidget extends Widget
{
    /**
     * Null with the sync switched off or for a user without the permission, either of
     * which leaves the widget off the dashboard.
     */
    #[\Override]
    public function component(): ?VueComponent
    {
        // The switch is asked first: a super user passes the gate whether or not the
        // permission is registered
        if (! filter_var(config('aether-listings-management.sync.enabled'), FILTER_VALIDATE_BOOL) || ! Gate::allows(Permissions::MANAGE_SYNC)) {
            return null;
        }

        return new VueComponent('listings-management-sync-widget', [
            ...app(SyncOverview::class)->data(),
            'settingsUrl' => cp_route('listings-management.settings'),
            'logUrl' => cp_route('listings-management.activity'),
        ]);
    }
}
