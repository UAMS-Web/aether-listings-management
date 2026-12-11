<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Statamic\Entries\Entry;

/**
 * The rule where the host binds none: every provider gets listings.
 */
final class EveryProviderQualifies implements ProviderEligibility
{
    /**
     * Every provider qualifies.
     *
     * @param  Entry  $provider  The provider's entry.
     */
    public function qualifies(Entry $provider): bool
    {
        return true;
    }
}
