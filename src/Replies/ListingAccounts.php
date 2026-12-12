<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepRecord;

/**
 * Which Google account a listing belongs to, from what the sweep and the import recorded. A reply is
 * addressed by account, and a stored review names only its listing.
 */
final class ListingAccounts
{
    /**
     * The account of a listing, or null when neither run has recorded it.
     *
     * @param  string  $listing  The listing's resource name, such as `locations/2`.
     */
    public function of(string $listing): ?string
    {
        // The sweep runs hourly, so its record is the newer of the two
        foreach ([ReviewSweepRecord::class, ReviewImportRecord::class] as $record) {
            $account = Values::str($record::query()->where('listing', $listing)->first()?->getAttribute('account'));

            if ($account !== '') {
                return $account;
            }
        }

        return null;
    }
}
