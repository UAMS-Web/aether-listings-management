<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

use Statamic\Entries\Entry;

interface ProviderEligibility
{
    /** Decide whether the host allows this published provider to have listings. */
    public function qualifies(Entry $provider): bool;
}
