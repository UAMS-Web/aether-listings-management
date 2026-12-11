<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Queue the listing sync when a published location or provider is saved, or
 * reaches its publication time. The add-on listens only where the sync is
 * switched on.
 */
final readonly class DispatchListingSync
{
    /** The seconds a job waits, so the saves that follow one another become one run. */
    public const int DELAY = 20;

    public function __construct(private Silos $silos) {}

    public function handle(EntrySaved|EntryScheduleReached $event): void
    {
        $entry = $event->entry;
        $content = ContentSettings::fromConfig(config('aether-listings-management.content'));

        // Statamic gives these events an entry; the check narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $entry instanceof Entry
            || ! in_array($entry->collectionHandle(), [$content->locations, $content->providers], true)
            || $entry->status() !== 'published') {
            return;
        }

        // With every silo off, a run would write nothing
        if (! array_any(array_keys($this->silos->silos), fn (int|string $silo): bool => $this->silos->mode((string) $silo) !== Mode::Off)) {
            return;
        }

        $connection = Values::str(config('aether-listings-management.sync.queue.connection')) ?: null;
        try {
            $driver = Queue::connection($connection);
        } catch (InvalidArgumentException) {
            // A mistyped name is said here, never thrown out of the save
            Log::warning('Listing sync names a queue connection that is not configured.', ['connection' => $connection]);

            return;
        }

        // Such a queue would run the sync inside the save, or drop it
        if ($driver instanceof SyncQueue || $driver instanceof NullQueue) {
            Log::warning('Listing sync needs a queue connection that stores jobs for a worker.');

            return;
        }

        SyncListingEntry::dispatch(Values::str($entry->id()))
            ->onConnection($connection)
            ->onQueue(Values::str(config('aether-listings-management.sync.queue.name')) ?: null)
            ->delay(self::DELAY)
            ->afterCommit();
    }
}
