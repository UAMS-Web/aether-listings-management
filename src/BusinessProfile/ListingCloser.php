<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Mark a listing permanently closed and clear what it says about the practice.
 *
 * The listing stays on the account and can be reopened: nothing here deletes it.
 */
final readonly class ListingCloser
{
    /** The fields a closure writes. */
    public const string MASK = 'openInfo.status,websiteUri,profile.description,phoneNumbers.primaryPhone,phoneNumbers.additionalPhones,labels,categories.additionalCategories';

    public function __construct(private Client $client) {}

    /**
     * @param  string  $listing  The listing's resource name, `locations/123`.
     * @return list<string> The URL attributes cleared after the fields.
     */
    public function close(string $listing): array
    {
        $this->client->patch($listing, [
            'openInfo' => ['status' => 'CLOSED_PERMANENTLY'],
            'websiteUri' => '',
            'profile' => ['description' => ''],
            'phoneNumbers' => ['primaryPhone' => '', 'additionalPhones' => []],
            'labels' => [],
            'categories' => ['additionalCategories' => []],
        ], self::MASK);

        $urls = $this->client->urlAttributes($listing);
        if ($urls !== []) {
            $this->client->clearAttributes($listing, $urls);
        }

        return $urls;
    }
}
