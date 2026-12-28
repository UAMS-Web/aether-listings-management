<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

/**
 * A synced listing as the statistics dashboard sees it.
 */
final readonly class ListingInfo
{
    /**
     * @param  string  $listing  The listing's resource name, as its figures are stored under.
     * @param  ?string  $locationEntryId  The clinic's entry.
     * @param  ?string  $providerEntryId  The provider's entry, for a provider's listing.
     * @param  string  $clinic  The clinic's name.
     * @param  ?string  $provider  The provider's name, for a provider's listing.
     * @param  list<string>  $serviceLines  The service lines of the provider for a provider's listing, otherwise of the location.
     * @param  ?string  $readThrough  The last day Google's figures were read to, `YYYY-MM-DD`, or null before the first read.
     * @param  string  $owner  Who owns the listing: the silo whose account groups it is read under, else its account group. Totals combine listings of one owner only; empty for a listing whose owner is not known, which counts as one owner.
     * @param  string  $ownerLabel  What a person calls the owner.
     */
    public function __construct(
        public string $listing,
        public ?string $locationEntryId,
        public ?string $providerEntryId,
        public string $clinic,
        public ?string $provider,
        public array $serviceLines,
        public ?string $readThrough,
        public string $owner = '',
        public string $ownerLabel = '',
    ) {}

    /**
     * Whether this is a provider's listing, rather than a location's.
     */
    public function isProvider(): bool
    {
        return $this->providerEntryId !== null;
    }

    /**
     * What a person calls the listing.
     */
    public function label(): string
    {
        return $this->provider === null ? $this->clinic : $this->provider.' at '.$this->clinic;
    }
}
