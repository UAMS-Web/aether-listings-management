<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Notifications;

/**
 * Resolve an eligible synced listing to the entries used by the host's listing sync.
 */
interface ReviewListingLookup
{
    /**
     * Return null for excluded, unowned, unmatched or ambiguous listings.
     *
     * @param  string  $location  The full Google location name, including its account.
     * @return array{locationEntryId: non-empty-string, providerEntryId: ?string}|null
     */
    public function entriesFor(string $location): ?array;
}
