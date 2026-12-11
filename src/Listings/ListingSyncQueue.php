<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * The configured queue the listing sync jobs go to.
 */
final readonly class ListingSyncQueue
{
    /**
     * Whether the configured connection keeps jobs for a worker. Where it does
     * not, why is logged.
     */
    public function keepsJobs(): bool
    {
        $connection = $this->connection();

        try {
            $driver = Queue::connection($connection);
        } catch (InvalidArgumentException) {
            // A mistyped name is said here, never thrown out of a save
            Log::warning('Listing sync names a queue connection that is not configured.', ['connection' => $connection]);

            return false;
        }

        // Such a queue would run the sync in the caller's request, or drop it
        if ($driver instanceof SyncQueue || $driver instanceof NullQueue) {
            Log::warning('Listing sync needs a queue connection that stores jobs for a worker.');

            return false;
        }

        return true;
    }

    /**
     * Queue one entry's sync, unless a job of its kind is already waiting for it.
     *
     * @param  string  $entryId  The entry.
     * @param  int  $delay  The seconds the job waits.
     * @param  bool  $recheck  Whether the job checks Google even where nothing changed here.
     */
    public function push(string $entryId, int $delay, bool $recheck = false): void
    {
        SyncListingEntry::dispatch($entryId, $recheck, $delay)
            ->onConnection($this->connection())
            ->onQueue(Values::str(config('aether-listings-management.sync.queue.name')) ?: null)
            ->delay($delay)
            ->afterCommit();
    }

    /** The configured connection, or null for the application's default. */
    private function connection(): ?string
    {
        return Values::str(config('aether-listings-management.sync.queue.connection')) ?: null;
    }
}
