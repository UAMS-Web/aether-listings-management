<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

use Illuminate\Support\Str;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ContentSettings;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\MetricSyncRecord;

/**
 * The listings the metric sync reads, named and grouped from the location and provider entries.
 */
final readonly class EntryListingDirectory implements ListingDirectory
{
    /**
     * @param  ContentSettings  $content  Names the field that holds each entry's service lines.
     * @param  Silos  $silos  Says which silo's account groups a listing is read under, which is its owner.
     */
    public function __construct(private ContentSettings $content, private Silos $silos) {}

    public function listings(): array
    {
        $rows = [];

        foreach (MetricSyncRecord::query()->orderBy('id')->get() as $record) {
            $row = $record->getAttributes();
            $rows[] = [
                'listing' => Values::str($row['listing'] ?? null),
                'location' => self::entryId($row['location_entry_id'] ?? null),
                'provider' => self::entryId($row['provider_entry_id'] ?? null),
                'through' => self::entryId($row['read_through'] ?? null),
                'account' => Values::str($row['account'] ?? null),
            ];
        }

        $ids = [];

        foreach ($rows as $row) {
            foreach ([$row['location'], $row['provider']] as $id) {
                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }
        }

        $entries = $this->entries($ids);
        $titles = [];
        $listings = [];

        foreach ($rows as $row) {
            $location = $row['location'] === null ? null : ($entries[$row['location']] ?? null);
            $provider = $row['provider'] === null ? null : ($entries[$row['provider']] ?? null);
            $source = $row['provider'] === null ? $location : $provider;

            $listings[] = new ListingInfo(
                $row['listing'],
                $row['location'],
                $row['provider'],
                $location instanceof Entry ? Values::str($location->get('title')) : $row['listing'],
                $provider instanceof Entry ? Values::str($provider->get('title')) : null,
                $source instanceof Entry ? $this->serviceLines($source, $titles) : [],
                $row['through'],
                ...$this->owner($row['account']),
            );
        }

        return $listings;
    }

    /**
     * Who owns the listings read under an account group.
     *
     * A silo is one brand's pair of account groups, so both of its groups have the one owner. A group no silo claims, or
     * more than one does, is its own owner, because nothing then says it shares one with another group.
     *
     * @return array{owner: string, ownerLabel: string}
     */
    private function owner(string $account): array
    {
        $silos = $this->silos->owners($account);
        $owner = count($silos) === 1 ? $silos[0] : $account;

        return ['owner' => $owner, 'ownerLabel' => $owner];
    }

    /**
     * An entry id from a column, null where the column is empty.
     */
    private static function entryId(mixed $value): ?string
    {
        $text = Values::str($value);

        return $text === '' ? null : $text;
    }

    /**
     * The published or draft entries with these ids, by id.
     *
     * @param  array<string, string>  $ids  Each id once.
     * @return array<string, mixed> The entry, or null where there is none, by id.
     */
    private function entries(array $ids): array
    {
        $found = [];

        foreach ($ids as $id) {
            $found[$id] = Entries::find($id);
        }

        return $found;
    }

    /**
     * The names of an entry's service lines.
     *
     * A value naming another entry takes that entry's title, and any other value is a term slug written as words.
     *
     * @param  array<string, string>  $titles  Titles already read, by value.
     * @return list<string>
     */
    private function serviceLines(Entry $entry, array &$titles): array
    {
        $value = $entry->get($this->content->serviceLineField);
        $lines = [];

        foreach (is_array($value) ? $value : [$value] as $item) {
            $text = Values::str($item);

            if ($text === '') {
                continue;
            }

            if (! isset($titles[$text])) {
                $linked = Entries::find($text);
                $titles[$text] = $linked instanceof Entry ? Values::str($linked->get('title')) : Str::headline($text);
            }

            $lines[$titles[$text]] = $titles[$text];
        }

        return array_values($lines);
    }
}
