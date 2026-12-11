<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

/**
 * What the listing sync did, for a person to read. A listing left for review or
 * in error is also held apart, one entry per store code, until a later run for
 * it settles, so routine entries never push it out.
 */
interface ActivityLog
{
    /**
     * Record one listing's step. The caller holds the sync lock, so there is one
     * writer at a time. A failure to record is logged, never thrown into a run.
     */
    public function record(SyncStep $step, string $entryId): void;

    /**
     * How many steps of the last day were logged after a time, however few of them recent() still lists.
     *
     * @param  int  $since  A Unix time, no more than a day back.
     * @return array<string, int> Action => count.
     */
    public function counts(int $since): array;

    /**
     * Whether what was logged can be read: an unreadable log lists nothing.
     */
    public function readable(): bool;

    /**
     * @return list<array<array-key, mixed>> The newest entries first: `time`, `store_code`, `silo`, `mode`, `action`, `reason` and `entry`.
     */
    public function recent(): array;

    /**
     * @return list<array<array-key, mixed>> The listings that need a person, newest first, with the same keys.
     */
    public function attention(): array;
}
