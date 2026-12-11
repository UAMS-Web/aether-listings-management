<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ModeStore;

/**
 * The saved silo modes, in a file under storage so that clearing the cache keeps them.
 */
final readonly class FileModeStore implements ModeStore
{
    public function __construct(private StateFile $file) {}

    public function all(): ?array
    {
        $saved = $this->file->read();

        return $saved === null ? null : array_map(Values::str(...), $saved);
    }

    public function save(array $modes, array $ifUnreadable = []): void
    {
        $this->file->update(static fn (?array $saved): array => array_replace($saved ?? $ifUnreadable, $modes));
    }
}
