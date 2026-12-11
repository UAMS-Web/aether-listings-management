<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

/**
 * How long data fetched from Google may be stored.
 */
interface RetentionPolicy
{
    /**
     * The most days a stored copy is kept, or null when there is no limit.
     */
    public function days(): ?int;
}
