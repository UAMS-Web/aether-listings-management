<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

/**
 * Find a review's listing in Google's account inventory before attaching it to an entry.
 */
final readonly class SiteReviewListingLookup implements ReviewListingLookup
{
    public function __construct(private Client $google, private Silos $silos, private ListingEntryMatcher $entries) {}

    public function entriesFor(string $location): ?array
    {
        if (preg_match('~\A(accounts/[0-9]+)/(locations/[0-9]+)\z~', $location, $parts) !== 1 || count($this->silos->owners($parts[1])) !== 1) {
            Log::notice('Skipped a review for a listing without one configured account owner.');

            return null;
        }

        [, $account, $name] = $parts;
        $identity = $this->google->listingIdentity($name);
        $storeCode = Values::str($identity['storeCode'] ?? null);
        if ($storeCode === '' || ($identity['name'] ?? null) !== $name) {
            Log::notice('Skipped a Google listing without a confirmed store code.', ['location' => $location]);

            return null;
        }

        $inventory = new ListingIndex;
        foreach (array_keys($this->google->accountGroups()) as $group) {
            foreach ($this->google->listingIdentitiesForStoreCode($group, $storeCode) as $listing) {
                $inventory->add($group, $listing);
            }
        }

        $match = $this->entries->match($inventory, $account, $name, $storeCode);
        if ($match === null) {
            Log::notice('Skipped a Google listing without one eligible entry match.', ['location' => $location]);
        }

        return $match;
    }
}
