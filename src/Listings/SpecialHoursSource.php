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
     * @param  mixed  $rows  What the entry holds in the field `mapping.location.special_hours` names.
     * @return mixed The merged rows, in the same shape.
     */
    public function rowsFor(Entry $location, mixed $rows): mixed;
}
