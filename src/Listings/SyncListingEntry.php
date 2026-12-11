<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Date;

/**
 * Sync one saved entry's listings: read the entry as it is when the job runs,
 * after a burst of saves, and hand it to the runner.
 *
 * Tries are unlimited, since waiting for the lock or for Google to take creates
 * again is not a failure, so the exceptions are limited instead.
 */
#[Backoff(SyncListingEntry::RETRY_AFTER)]
#[MaxExceptions(SyncListingEntry::FAILURES)]
#[Timeout(SyncListingEntry::TIMEOUT)]
#[Tries(SyncListingEntry::TRIES)]
#[UniqueFor(SyncListingEntry::UNIQUE_FOR)]
final class SyncListingEntry implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The seconds before each retry of a failed run. */
    public const array RETRY_AFTER = [30, 60, 120, 300, 600];

    /** The failures after which the job is given up. */
    public const int FAILURES = 5;

    /** The seconds one run may take. */
    public const int TIMEOUT = 60;

    /** No limit on tries. */
    public const int TRIES = 0;

    /** The seconds a queued job keeps another for its entry from being queued, should it never start. */
    public const int UNIQUE_FOR = 1800;

    public function __construct(public readonly string $entryId) {}

    public function uniqueId(): string
    {
        return $this->entryId;
    }

    public function handle(ListingSyncRunner $runner): void
    {
        $resume = $runner->run($this->entryId);

        if ($resume !== null) {
            $this->release(Date::createFromTimestamp($resume));
        }
    }
}
