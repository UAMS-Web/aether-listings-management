<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceQuery;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceReport;

/**
 * The listing statistics dashboard: trends, comparison with the period before, and roll-ups.
 */
final class PerformanceController extends CpController
{
    public function index(Request $request, PerformanceReport $report, Access $access): Response
    {
        $user = User::current();
        $now = DateTimeImmutable::createFromInterface(Date::now());
        $query = PerformanceQuery::fromRequest($request, $now);

        return Inertia::render('listings-management::Performance', [
            'unconfigured' => $user !== null && $access->isUnconfigured($user),
            'report' => $user === null ? null : $report->build($user, $query, $now),
            'filters' => [
                'from' => $query->from,
                'to' => $query->to,
                'compare' => $query->compare,
                'clinic' => $query->clinic,
                'provider' => $query->provider,
                'service_line' => $query->serviceLine,
                'type' => $query->type,
            ],
            'noServiceLine' => PerformanceReport::NO_LINE,
            'url' => cp_route('listings-management.performance'),
            'exportUrl' => $user !== null && $user->hasPermission('export performance metrics') && Route::has('statamic.cp.listings-management.performance.export')
                ? cp_route('listings-management.performance.export', $query->toQuery())
                : null,
            'lagDays' => PerformanceReport::LAG_DAYS,
        ]);
    }
}
