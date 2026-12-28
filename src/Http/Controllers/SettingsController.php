<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Facades\CP\Toast;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Credentials;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ModeStore;
use UAMSWeb\Aether\People\ListingsManagement\Listings\QueueAllListings;

/**
 * The listing sync settings: each silo's mode, and the queue-all action.
 */
final class SettingsController extends CpController
{
    /**
     * Show the silos as configured. Credentials are only said to be set or not.
     */
    public function edit(Silos $silos, Credentials $credentials, ModeStore $modes, ProductionCheck $production): Response
    {
        $rows = [];

        foreach ($silos->silos as $name => $silo) {
            $name = (string) $name;
            $rows[] = [
                'name' => $name,
                'brand' => $silo['brand'],
                'providerAccount' => $silo['accounts']['provider'],
                'locationAccount' => $silo['accounts']['location'],
                // What is set, before the cap that a site other than production applies
                'mode' => Mode::effective($silos->modes[$name] ?? null, true)->value,
            ];
        }

        return Inertia::render('listings-management::Settings', [
            'silos' => $rows,
            'production' => $silos->isProduction,
            'notProduction' => $production->reason,
            'productionFix' => $production->fix,
            'credentialsSet' => $credentials->isComplete(),
            'unreadable' => $modes->all() === null,
            'saveUrl' => cp_route('listings-management.settings.update'),
            'queueUrl' => cp_route('listings-management.queue-all'),
            'activityUrl' => cp_route('listings-management.activity'),
        ]);
    }

    /**
     * Save the posted modes over those already saved, so a page left open does
     * not undo a change it did not make. A name that is no silo is left out.
     */
    public function update(Request $request, Silos $silos, ModeStore $modes): RedirectResponse
    {
        $request->validate(['modes' => ['present', 'array'], 'modes.*' => [Rule::enum(Mode::class)]]);

        // The rule above leaves only strings, which this narrows the type to
        // @pest-mutate-ignore: UnwrapArrayMap
        $posted = array_map(Values::str(...), array_intersect_key(Values::arr($request->input('modes')), $silos->silos));

        // If the file is unreadable, keep every silo that was not edited off.
        $modes->save($posted, array_fill_keys(array_keys($silos->silos), Mode::Off->value));
        Toast::success('Silo modes saved.');

        return back();
    }

    /**
     * Queue a sync of every published location and provider.
     */
    public function queueAll(QueueAllListings $listings): RedirectResponse
    {
        $queued = $listings->queue();

        match ($queued) {
            null => Toast::error('The queue connection keeps no jobs for a worker, so nothing was queued.'),
            0 => Toast::info('Nothing to queue: every silo is off, or nothing is published.'),
            default => Toast::success("Queued a sync for {$queued} providers and locations."),
        };

        return back();
    }
}
