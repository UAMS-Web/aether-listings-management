<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

/**
 * What the sync keeps about the listings it has written, where a cache clear does not reach it.
 *
 * Without these a clear makes the sync forget a listing it created that Google does not show yet, so it creates a
 * second one, and forget the photos it sent, so it sends them again.
 */
interface ListingRecords
{
    /**
     * The name Google gave a listing, and whether it is yet to appear in the inventory.
     *
     * @param  string  $key  The key of the listing's record.
     * @return array{listing?: string, awaiting_inventory?: bool} Empty when nothing is kept.
     */
    public function listing(string $key): array;

    /**
     * Keep a listing's record, replacing what was kept.
     *
     * @param  string  $key  The key of the listing's record.
     * @param  array{listing: string, awaiting_inventory?: bool}  $record  The record.
     */
    public function keepListing(string $key, array $record): void;

    /**
     * The photo addresses sent to a listing.
     *
     * @param  string  $key  The key of the listing's photos.
     * @return list<string>
     */
    public function photos(string $key): array;

    /**
     * Keep the photo addresses sent to a listing, replacing what was kept.
     *
     * @param  string  $key  The key of the listing's photos.
     * @param  list<string>  $addresses  The addresses.
     */
    public function keepPhotos(string $key, array $addresses): void;
}
