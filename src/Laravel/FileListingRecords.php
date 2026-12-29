<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Laravel;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ListingRecords;

/**
 * The listings' names and sent photos, in a file under storage so that clearing the cache keeps them.
 *
 * Earlier versions kept these in the cache, under the same keys. A key the file does not hold yet is read from the
 * cache and written to the file, so a record already there is used and from then on survives a clear.
 */
final readonly class FileListingRecords implements ListingRecords
{
    public function __construct(private StateFile $file) {}

    public function listing(string $key): array
    {
        $kept = Values::arr($this->read()['listings'] ?? null)[$key] ?? null;
        if (is_array($kept)) {
            return self::record($kept);
        }

        $cached = self::record(Values::arr(Cache::get($key)));
        if (isset($cached['listing'])) {
            $this->keepListing($key, $cached);
        }

        return $cached;
    }

    public function keepListing(string $key, array $record): void
    {
        $this->file->update(static function (?array $saved) use ($key, $record): array {
            $saved ??= throw self::unreadable();
            $listings = Values::arr($saved['listings'] ?? null);
            $listings[$key] = $record;

            return [...$saved, 'listings' => $listings];
        });
    }

    public function photos(string $key): array
    {
        $kept = Values::arr($this->read()['photos'] ?? null)[$key] ?? null;
        if (is_array($kept)) {
            return self::addresses($kept);
        }

        $cached = self::addresses(Values::arr(Cache::get($key)));
        if ($cached !== []) {
            $this->keepPhotos($key, $cached);
        }

        return $cached;
    }

    public function keepPhotos(string $key, array $addresses): void
    {
        $this->file->update(static function (?array $saved) use ($key, $addresses): array {
            $saved ??= throw self::unreadable();
            $photos = Values::arr($saved['photos'] ?? null);
            $photos[$key] = $addresses;

            return [...$saved, 'photos' => $photos];
        });
    }

    /**
     * Everything kept. A file that cannot be read stops the run, because treating it as empty would send a
     * photo again, or create a listing a second time, and the next write would replace what it holds.
     *
     * @return array<array-key, mixed>
     */
    private function read(): array
    {
        return $this->file->read() ?? throw self::unreadable();
    }

    private static function unreadable(): RuntimeException
    {
        return new RuntimeException('The listing records could not be read, so the sync stops rather than send again what it has already sent.');
    }

    /**
     * The parts of a stored value that make a listing's record.
     *
     * @param  array<array-key, mixed>  $value
     * @return array{listing?: string, awaiting_inventory?: bool}
     */
    private static function record(array $value): array
    {
        $record = [];
        if (is_string($value['listing'] ?? null)) {
            $record['listing'] = $value['listing'];
        }

        if (($value['awaiting_inventory'] ?? false) === true) {
            $record['awaiting_inventory'] = true;
        }

        return $record;
    }

    /**
     * The photo addresses among stored values, each once.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function addresses(array $values): array
    {
        return array_values(array_unique(array_filter($values, is_string(...))));
    }
}
