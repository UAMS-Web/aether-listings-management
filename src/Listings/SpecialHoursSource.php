<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Statamic\Entries\Entry;

/**
 * The holiday hours and temporary changes of a location, as the host merges them
 * with whatever closures apply to it. With none bound, the sync leaves the
 * special hours on Google as they are.
 */
interface SpecialHoursSource
{
    /**
     * The merged special-hours rows of a location.
     *
     * @param  Entry  $location  The location's entry.
     * @return mixed The rows, in the shape of the special hours field.
     */
    public function rowsFor(Entry $location): mixed;
}
