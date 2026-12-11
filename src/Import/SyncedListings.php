<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReadBudget;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

/**
 * The listings the site syncs: those of every silo's account groups that the
 * site matches to an entry.
 */
final readonly class SyncedListings
{
    /**
     * @param  Client  $client  Lists each account group's listings.
     * @param  ReviewListingLookup  $lookup  Says which listings the site syncs, and their entries.
     * @param  Silos  $silos  Names the account groups.
     * @param  ReadBudget  $budget  The pace of the listing reads.
     */
    public function __construct(
        private Client $client,
        private ReviewListingLookup $lookup,
        private Silos $silos,
        private ReadBudget $budget = new ReadBudget,
    ) {}

    /**
     * List every synced listing.
     *
     * An account group Google refuses is named and logged, and the others are
     * still listed.
     *
     * @return array{listings: array<string, array{account: string, listing: string, location_entry_id: string, provider_entry_id: ?string}>, unmatched: int, refused: array<string, string>} Listings by name, how many were left out, and why each refused account group was.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    public function all(): array
    {
        $found = [];
        $unmatched = 0;
        $refused = [];

        foreach ($this->accounts() as $account) {
            try {
                $listings = $this->budget->read(fn (): array => $this->client->listings($account));
            } catch (RateLimitedException|UnavailableException $passing) {
                throw $passing;
            } catch (ApiException $apiException) {
                $refused[$account] = $apiException->getMessage();
                Log::warning('The listings of '.$account.' could not be read: '.$apiException->getMessage());

                continue;
            }

            foreach ($listings as $listing) {
                $name = Values::str(Values::arr($listing)['name'] ?? null);
                $entries = $name === '' ? null : $this->lookup->entriesFor($account.'/'.$name);

                if ($entries === null) {
                    $unmatched++;

                    continue;
                }

                $found[$name] = [
                    'account' => $account,
                    'listing' => $name,
                    'location_entry_id' => $entries['locationEntryId'],
                    'provider_entry_id' => $entries['providerEntryId'],
                ];
            }
        }

        return ['listings' => $found, 'unmatched' => $unmatched, 'refused' => $refused];
    }

    /**
     * The account groups of every silo, each once.
     *
     * @return list<string>
     */
    private function accounts(): array
    {
        $accounts = [];

        foreach ($this->silos->silos as $silo) {
            foreach ($silo['accounts'] as $account) {
                if ($account !== '') {
                    $accounts[$account] = $account;
                }
            }
        }

        // The caller only walks the values, whatever their keys
        // @pest-mutate-ignore: UnwrapArrayValues
        return array_values($accounts);
    }
}
