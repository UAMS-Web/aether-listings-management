<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Statamic\Console\RunsInPlease;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncEntries;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingSyncRunner;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncStep;

/**
 * Sync listings now, in the foreground, printing one line for each.
 */
#[Description('Sync Google Business Profile listings now')]
#[Signature('statamic:listings-management:sync
    {entries?* : Ids of provider and location entries}
    {--all : Every published provider and location}
    {--silo= : Only the listings of this silo}
    {--dry-run : Run every silo that is not off as a dry run}')]
final class SyncListings extends Command
{
    use RunsInPlease;
    use WarnsOffProduction;

    /** The seconds the run holds the sync lock, should it be killed before releasing it. */
    public const int LOCK_SECONDS = 3600;

    public function handle(ListingSyncRunner $runner, ListingSyncEntries $listings, Silos $silos, ProductionCheck $production): int
    {
        $ids = Values::arr($this->argument('entries'));

        $all = $this->option('all') === true;

        if (($ids === []) !== $all) {
            $this->error('Give entry ids or --all, one of the two.');

            return self::FAILURE;
        }

        // Given and empty is a silo that does not exist, never every silo
        $silo = $this->option('silo') === null ? null : Values::str($this->option('silo'));

        if ($silo !== null && ! $silos->has($silo)) {
            $this->error('Unknown silo: '.$silo.'. Known silos: '.implode(', ', array_keys($silos->silos)));

            return self::FAILURE;
        }

        $failed = false;
        $entries = $ids === [] ? $listings->all() : [];

        foreach ($ids as $id) {
            $id = Values::str($id);
            $entry = Entries::find($id);

            if ($entry instanceof Entry && $listings->takes($entry)) {
                $entries[] = $entry;
            } else {
                $this->error($id.' is not a published provider or location');
                $failed = true;
            }
        }

        if ($entries === []) {
            $this->error('Nothing to sync');

            return self::FAILURE;
        }

        $lock = Cache::lock(ListingSyncRunner::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error('A sync is already running. Try again when it finishes.');

            return self::FAILURE;
        }

        try {
            if ($this->option('dry-run') !== true) {
                $this->warnOffProduction($silos, $production);
            }

            // Off the production host every live silo is a dry run, which is what a dry run asks for
            $steps = $runner->byHand($entries, $this->option('dry-run') ? new Silos($silos->silos, $silos->modes, false) : $silos, $silo);
            $failed = $this->report($steps) || $failed;
        } catch (ApiException $apiException) {
            $this->error('Stopped: '.$apiException->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Print each step, stopping where Google takes no more.
     *
     * @param  iterable<SyncStep>  $steps  The run, done one listing at a time as it is read.
     * @return bool Whether anything needs a person or another run.
     */
    private function report(iterable $steps): bool
    {
        $failed = false;
        $counts = [];

        foreach ($steps as $step) {
            $outcome = $step->outcome;
            // A listing Google does not show yet needs only another run, not a person
            $action = $step->action();
            $counts[$action->value] = ($counts[$action->value] ?? 0) + 1;
            $this->line(implode('  ', [$step->item->storeCode, $step->item->silo, $step->mode->value, $action->value, $step->reason()]));
            $failed = $failed || $action === Action::Review || $action === Action::Error;

            // Only a create held for the day has a time to resume at
            if ($outcome?->resumeAt !== null) {
                $this->error('Stopped: creates are paused until '.CreateQuota::format($outcome->resumeAt).'. Run again after that.');
                $failed = true;

                break;
            }

            if ($outcome?->retryable === true) {
                $this->error('Stopped: Google is rate limiting this account. Run again later.');
                $failed = true;

                break;
            }
        }

        ksort($counts);
        $this->info('Done: '.($counts === [] ? 'no listings' : implode(', ', array_map(static fn (string $action, int $count): string => $count.' '.$action, array_keys($counts), $counts))));

        return $failed;
    }
}
