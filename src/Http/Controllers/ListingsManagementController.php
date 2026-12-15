<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\ControlPanel\Screens;

/**
 * The landing screen of the Listings Management navigation item: the screens the user may open.
 */
final class ListingsManagementController extends CpController
{
    public function index(): Response
    {
        $screens = Screens::for(User::current());

        // Nothing here is the user's to open, so the screen is not either
        abort_if($screens === [], 403);

        return Inertia::render('listings-management::Landing', [
            'screens' => array_map(static fn (array $screen): array => [
                'title' => $screen['title'],
                'description' => $screen['description'],
                'icon' => $screen['icon'],
                'url' => cp_route($screen['route']),
            ], $screens),
        ]);
    }
}
