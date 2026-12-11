<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;

/**
 * The listing sync activity log, filtered by action and silo.
 */
final class ActivityController extends CpController
{
    public function index(Request $request, ActivityLog $log, Silos $silos): Response
    {
        $action = Action::tryFrom(Values::str($request->query('action')))->value ?? '';
        $silo = Values::str($request->query('silo'));

        return Inertia::render('listings-management::Activity', [
            'unreadable' => ! $log->readable(),
            'recent' => self::rows($log->recent(), $action, $silo),
            'attention' => self::rows($log->attention(), $action, $silo),
            'actions' => array_column(array_filter(Action::cases(), static fn (Action $case): bool => $case !== Action::Noop), 'value'),
            'silos' => array_map(strval(...), array_keys($silos->silos)),
            'action' => $action,
            'silo' => $silo,
            'url' => cp_route('listings-management.activity'),
            'settingsUrl' => cp_route('listings-management.settings'),
        ]);
    }

    /**
     * The entries the filters keep, an empty filter keeping all, with their times written out.
     *
     * @param  list<array<array-key, mixed>>  $entries
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $entries, string $action, string $silo): array
    {
        $kept = array_filter($entries, static fn (array $entry): bool => ($action === '' || ($entry['action'] ?? null) === $action)
            && ($silo === '' || ($entry['silo'] ?? null) === $silo));
        $zone = Values::str(config('app.timezone'));

        return array_values(array_map(static function (array $entry) use ($zone): array {
            $time = $entry['time'] ?? null;

            return [...$entry, 'time' => is_int($time) ? Carbon::createFromTimestamp($time, $zone)->format('Y-m-d H:i') : ''];
        }, $kept));
    }
}
