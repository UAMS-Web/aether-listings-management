<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;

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

    /** The seconds a queued job keeps another for its entry from being queued, should it never start. */
    public int $uniqueFor;

    public function __construct(public readonly string $entryId)
    {
        $this->tries = 0;
        $this->maxExceptions = 5;
        $this->timeout = 60;
        $this->uniqueFor = 1800;
    }

    public function uniqueId(): string
    {
        return $this->entryId;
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
        $resume = $runner->run($this->entryId);

        if ($resume !== null) {
            $this->release(Date::createFromTimestamp($resume));
        }
    }
}
