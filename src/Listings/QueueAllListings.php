<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Queue the sync of every published location and provider, spaced out so a full
 * pass stays inside Google's rate limits. Each is checked against Google, even
 * where nothing changed since it was last settled.
 */
final readonly class QueueAllListings
{
    /** The most jobs started in a minute where none is configured. */
    public const int PER_MINUTE = 4;

    public function __construct(
        private ListingSyncEntries $entries,
        private ListingSyncQueue $queue,
        private Silos $silos,
    ) {}

    /**
     * @return ?int How many entries the pass covers, one already waiting from an earlier pass included, or null where the queue keeps no jobs.
     */
    public function queue(): ?int
    {
        // With every silo off, a run would write nothing
        if (! array_any(array_keys($this->silos->silos), fn (int|string $silo): bool => $this->silos->mode((string) $silo) !== Mode::Off)) {
            return 0;
        }

        if (! $this->queue->keepsJobs()) {
            return null;
        }

        $configured = config('aether-listings-management.sync.per_minute');
        $perMinute = filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => self::PER_MINUTE]]);
        // Rounded up, so no minute holds one start too many
        $spacing = (int) ceil(60 / $perMinute);

        $entries = $this->entries->all();

        foreach ($entries as $position => $entry) {
            $this->queue->push(Values::str($entry->id()), $position * $spacing, true);
        }

        return \count($entries);
    }
}
