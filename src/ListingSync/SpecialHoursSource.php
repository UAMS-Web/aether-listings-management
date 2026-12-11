<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

use Statamic\Entries\Entry;

interface SpecialHoursSource
{
    /**
     * Return the location's special hours, including any site-wide closures it observes.
     *
     * @return array<array-key, mixed> Rows in the add-on's special hours mapping format.
     */
    public function forLocation(Entry $location): array;
}
