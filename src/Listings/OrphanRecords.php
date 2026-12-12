<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

/**
 * What the sync keeps to trace a listing back to its entries after they are unpublished, changed or deleted, and
 * when each listing was first seen without a published entry behind it.
 *
 * The record cannot live on an entry, which a deletion removes.
 */
interface OrphanRecords
{
    /**
     * Every listing the sync has been asked for, by store code.
     *
     * @return array<string, array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}>
     */
    public function listings(): array;

    /**
     * Keep where listings come from. A store code already kept is replaced.
     *
     * @param  array<string, array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}>  $rows
     */
    public function remember(array $rows): void;

    /**
     * The listings first seen without a published entry, by store code.
     *
     * @return array<string, array{cause: string, since: int, closed: ?int}> The cause, when it was first seen, and when it was closed.
     */
    public function orphans(): array;

    /**
     * Replace the orphans.
     *
     * @param  array<string, array{cause: string, since: int, closed: ?int}>  $orphans
     */
    public function record(array $orphans): void;

    /**
     * Stop keeping a listing, and any record of it as orphaned.
     */
    public function forget(string $storeCode): void;

    /**
     * Whether what was kept can be read: an unreadable record is never treated as an empty one.
     */
    public function readable(): bool;
}
