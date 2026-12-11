<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Statamic\Entries\Entry;

/**
 * Whether a provider entry gets listings of its own. The host binds its rule;
 * with none bound, every provider does.
 */
interface ProviderEligibility
{
    /**
     * Whether the provider may have a listing.
     *
     * @param  Entry  $provider  The provider's entry.
     */
    public function qualifies(Entry $provider): bool;
}
