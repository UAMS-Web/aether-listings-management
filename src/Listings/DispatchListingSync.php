<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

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

    public function __construct(private Silos $silos, private ListingSyncQueue $queue, private ListingSyncEntries $entries) {}

    public function handle(EntrySaved|EntryScheduleReached $event): void
    {
        $entry = $event->entry;

        // Statamic gives these events an entry; the check narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $entry instanceof Entry || ! $this->entries->takes($entry)) {
            return;
        }

        // With every silo off, a run would write nothing
        if (! array_any(array_keys($this->silos->silos), fn (int|string $silo): bool => $this->silos->mode((string) $silo) !== Mode::Off)) {
            return;
        }

        if ($this->queue->keepsJobs()) {
            $this->queue->push(Values::str($entry->id()), self::DELAY, false);
        }
    }
}
