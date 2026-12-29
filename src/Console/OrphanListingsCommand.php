<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Statamic\Console\RunsInPlease;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingCloser;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ActivityLog;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanListings;
use UAMSWeb\Aether\People\ListingsManagement\Listings\OrphanRecords;

/**
 * Report the listings no published entry stands behind, and close each after 14 days.
 */
#[Description('Report orphaned Google Business Profile listings and close each after 14 days')]
#[Signature('statamic:listings-management:orphans
    {--report : Only report, closing nothing}
    {--dry-run : Run every silo that is not off as a dry run}')]
final class OrphanListingsCommand extends Command
{
    use RunsInPlease;
    use WarnsOffProduction;

    /**
     * The seconds the run holds the sync lock, should it be killed before releasing it.
     *
     * A run releases the lock itself, so no test can see the bound.
     */
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const int LOCK_SECONDS = 3600;

    public function handle(OrphanListings $orphans, OrphanRecords $records, Client $google, Silos $silos, ProductionCheck $production, ListingCloser $closer, ActivityLog $log): int
    {
        if (! $records->readable()) {
            $this->error('The orphan records could not be read, so nothing was checked.');

            return self::FAILURE;
        }

        $lock = Cache::lock(ListingSyncRunner::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error('A sync is already running. Try again when it finishes.');

            return self::FAILURE;
        }

        try {
            $index = ListingIndex::fromClient($google, array_keys($google->accountGroups()));
            $now = Date::now()->getTimestamp();
            $report = $orphans->check($now, $index);
            $this->printReport($report);

            if ($this->option('report') === true) {
                return self::SUCCESS;
            }

            if ($this->option('dry-run') !== true) {
                $this->warnOffProduction($silos, $production);
            }

            // Off the production host every live silo is a dry run, which is what a dry run asks for
            $steps = $orphans->close($now, $report, $index, $this->option('dry-run') === true ? new Silos($silos->silos, $silos->modes, false) : $silos, $closer, $log);

            foreach ($steps as $step) {
                $this->line(implode('  ', [$step->item->storeCode, $step->mode->value, $step->action()->value, $step->reason()]));
            }

            return self::SUCCESS;
        } catch (ApiException $apiException) {
            $this->error('Stopped: '.$apiException->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}>  $report
     */
    private function printReport(array $report): void
    {
        foreach ($report as $row) {
            $this->line(implode('  ', [
                $row['store_code'],
                Values::str($row['silo']),
                $row['cause'],
                'since '.Date::createFromTimestamp($row['since'])->toDateString(),
                $row['closed'] === null ? $row['days_left'].' days left' : 'closed '.Date::createFromTimestamp($row['closed'])->toDateString(),
            ]));
        }

        $this->info($report === [] ? 'No orphaned listings.' : count($report).' orphaned '.(count($report) === 1 ? 'listing' : 'listings'));
    }
}
