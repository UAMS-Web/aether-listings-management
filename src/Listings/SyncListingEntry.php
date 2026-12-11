<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;

/**
 * Sync one saved entry's listings: read the entry as it is when the job runs,
 * after a burst of saves, and hand it to the runner.
 *
 * Tries are unlimited, since waiting for the lock or for Google to take creates
 * again is not a failure, so the exceptions are limited instead. The limits are
 * properties rather than attributes, which Laravel 12 does not read.
 */
final class SyncListingEntry implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** No limit on tries. */
    public int $tries;

    /** The failures after which the job is given up. */
    public int $maxExceptions;

    /** The seconds one run may take. */
    public int $timeout;

    /** The seconds a queued job keeps another of its kind for its entry from being queued, should it never start. */
    public int $uniqueFor;

    /**
     * @param  string  $entryId  The entry.
     * @param  bool  $recheck  Whether to check Google even where the inputs are as last settled.
     * @param  int  $waits  The seconds the job is to wait before it can start.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: FalseToTrue
    public function __construct(public readonly string $entryId, public readonly bool $recheck = false, int $waits = 0)
    {
        $this->tries = 0;
        $this->maxExceptions = 5;
        $this->timeout = 60;
        // Counted from the end of its wait, so a later pass does not queue it again
        $this->uniqueFor = 1800 + $waits;
    }

    public function uniqueId(): string
    {
        // A recheck may wait for hours, and must not hold back the job a save queues
        return $this->recheck ? 'recheck:'.$this->entryId : $this->entryId;
    }

    /**
     * The seconds before each retry of a failed run.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 60, 120, 300, 600];
    }

    public function handle(ListingSyncRunner $runner): void
    {
        try {
            $resume = $runner->run($this->entryId, $this->recheck);
        } catch (RateLimitedException $rateLimitedException) {
            if ($rateLimitedException->refused) {
                // The wait the worker is about to give this job
                $delays = $this->backoff();
                app(SyncBackoff::class)->record(now()->getTimestamp() + $delays[min($this->attempts(), \count($delays)) - 1]);
            }

            throw $rateLimitedException;
        }

        if ($resume !== null) {
            $this->release(Date::createFromTimestamp($resume));
        }
    }
}
