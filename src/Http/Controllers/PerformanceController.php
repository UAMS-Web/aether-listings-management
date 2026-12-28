<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Performance\PerformanceExport;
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
                'owner' => $query->owner,
            ],
            'noServiceLine' => PerformanceReport::NO_LINE,
            'url' => cp_route('listings-management.performance'),
            'exportUrl' => $user !== null && $user->hasPermission('export performance metrics') && Route::has('statamic.cp.listings-management.performance.export')
                ? cp_route('listings-management.performance.export', $query->toQuery())
                : null,
            'lagDays' => PerformanceReport::LAG_DAYS,
        ]);
    }

    /**
     * The daily figures of the chosen range and filters as a CSV file, for the listings the user may see.
     */
    public function export(Request $request, PerformanceReport $report): StreamedResponse
    {
        $user = User::current();

        // The route's permission lets a person in; with no user to scope the rows to, nothing is sent
        abort_if($user === null, 403);

        $now = DateTimeImmutable::createFromInterface(Date::now());
        $query = PerformanceQuery::fromRequest($request, $now);
        $rollup = $request->boolean('rollup');
        $rows = $report->rows($user, $query, $now);
        $notes = $report->coverageNotes($user, $query, $now);
        $name = sprintf('listing-statistics-%s-to-%s%s.csv', $query->from, $query->to, $rollup ? '-totals' : '');

        return response()->streamDownload(static function () use ($rollup, $rows, $notes): void {
            $stream = fopen('php://output', 'wb') ?: throw new RuntimeException('The response cannot be written.');

            $rollup
                ? PerformanceExport::write($stream, PerformanceExport::ROLLUP_HEADER, PerformanceExport::rollup($rows))
                : PerformanceExport::write($stream, PerformanceExport::DAILY_HEADER, $rows);

            // After the rows, so a file with none still says what it covers
            PerformanceExport::notes($stream, $notes);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
