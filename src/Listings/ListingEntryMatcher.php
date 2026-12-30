<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use RuntimeException;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\Page;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\EntryData;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\FieldMapper;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Match an existing Google listing to published entries using the sync's store codes.
 */
final readonly class ListingEntryMatcher
{
    /** @param array<array-key, mixed> $mapping The listing add-on's field mapping. */
    public function __construct(
        private FieldMapper $mapper,
        private Silos $silos,
        private ProviderEligibility $providerEligibility,
        private array $mapping,
        private ContentSettings $content = new ContentSettings,
    ) {}

    /**
     * Resolve an exact account and location in the same inventory the sync uses.
     *
     * @return array{locationEntryId: non-empty-string, providerEntryId: ?string}|null
     */
    public function match(ListingIndex $inventory, string $account, string $location, string $storeCode): ?array
    {
        $remote = $inventory->find($storeCode);
        if (count($remote) !== 1 || $remote[0]['account'] !== $account || ($remote[0]['listing']['name'] ?? null) !== $location) {
            return null;
        }

        return $this->matchContent($account, $storeCode);
    }

    /**
     * Identify the single published entry pair that claims a store code in this account.
     *
     * @return array{locationEntryId: non-empty-string, providerEntryId: ?string}|null
     */
    public function matchContent(string $account, string $storeCode): ?array
    {
        $matches = $this->claims($account, $storeCode);

        if (count($matches) !== 1 || $matches[0]['excluded']) {
            return null;
        }

        return ['locationEntryId' => $matches[0]['locationEntryId'], 'providerEntryId' => $matches[0]['providerEntryId']];
    }

    /**
     * Every published entry pair that claims a store code in this account, the excluded ones included.
     *
     * @return list<array{locationEntryId: non-empty-string, providerEntryId: ?string, excluded: bool}>
     */
    public function claims(string $account, string $storeCode): array
    {
        $owners = $this->silos->owners($account);
        if (count($owners) !== 1) {
            return [];
        }
        [$owner] = $owners;

        // An underscore can belong to either slug. Query all possible splits, then regenerate the code.
        $locationSlugs = [];
        $providerSlugs = [];
        $pieces = explode('_', $storeCode);
        // The split before the first piece is the whole code as a location, and a provider with no slug
        foreach (array_keys($pieces) as $split) {
            $providerSlugs[] = implode('_', array_slice($pieces, 0, $split));
            $locationSlugs[] = implode('_', array_slice($pieces, $split));
        }

        // A code built from IDs holds no slug, so every published entry is a candidate
        if (str_starts_with($storeCode, FieldMapper::ID_CODE_PREFIX)) {
            $locationSlugs = null;
            $providerSlugs = null;
        }

        $locations = $this->publishedEntries($this->content->locations, $locationSlugs);
        $providers = $this->publishedEntries($this->content->providers, $providerSlugs);
        $providerMapping = Values::arr($this->mapping['provider'] ?? null);
        $matches = [];
        foreach ($locations as $entry) {
            $data = $this->locationData($entry);
            if ($this->mapper->silo($data, $this->silos) !== $owner) {
                continue;
            }

            $id = self::idOf($entry);

            if ($this->silos->account($owner, Kind::Location) === $account && $this->mapper->locationStoreCode($data) === $storeCode) {
                $matches[] = ['locationEntryId' => $id, 'providerEntryId' => null, 'excluded' => $this->mapper->locationExcluded($data)];
            }

            if ($this->silos->account($owner, Kind::Provider) !== $account) {
                continue;
            }

            foreach ($providers as $provider) {
                $person = self::identity($provider, $this->mappedValues($provider, $providerMapping['exclude'] ?? null, $providerMapping['wordpress_source'] ?? null));
                if ($this->mapper->providerStoreCode($person, $data) !== $storeCode || ! in_array($id, Values::arr($provider->get($this->content->providerLocations)), true)) {
                    continue;
                }

                $matches[] = [
                    'locationEntryId' => $id,
                    'providerEntryId' => self::idOf($provider),
                    'excluded' => $this->mapper->providerExcluded($person, $data) || ! $this->providerEligibility->qualifies($provider),
                ];
            }
        }

        return $matches;
    }

    /** @param ?list<string> $slugs Null for every published entry.
     * @return list<Entry>
     */
    private function publishedEntries(string $collection, ?array $slugs): array
    {
        $entries = [];
        /** @var EntryQueryBuilder $query */
        $query = Entries::query();
        $query->where('collection', $collection);
        // Only narrows the query: the store code comparison decides which entries match
        // @pest-mutate-ignore: RemoveMethodCall
        if ($slugs !== null) {
            $query->whereIn('slug', $slugs);
        }

        $query->whereStatus('published');

        $result = $query->get();
        if (! is_iterable($result)) {
            throw new RuntimeException('The listing entry query did not return entries.');
        }

        foreach ($result as $entry) {
            // The query returns entries only; the check narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($entry instanceof Entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    public function locationData(Entry $entry): EntryData
    {
        $handles = Values::arr($this->mapping['location'] ?? null);
        $exclude = $handles['exclude'] ?? null;
        $values = $this->mappedValues($entry, $exclude, $handles['exclude_providers'] ?? null, $handles['brand_query'] ?? null, $handles['types'] ?? null, $handles['wordpress_source'] ?? null);
        $brandField = Values::str($handles['brand'] ?? null);
        // A blank handle reads nothing, so entering here would change nothing
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if ($brandField !== '') {
            $reference = $entry->get($brandField);
            $brandId = Values::str(\is_array($reference) ? ($reference[0] ?? null) : $reference);
            $brand = Entries::find($brandId);
            $values[$brandField] = $brand instanceof Entry && $brand->collectionHandle() === $this->content->organizations ? $brand->slug() : null;
        }

        $parentPage = $entry->parent();
        $parent = $parentPage instanceof Page ? $parentPage->entry() : null;

        return self::identity($entry, $values, $parent instanceof Entry ? self::identity($parent, $this->mappedValues($parent, $exclude, $handles['wordpress_source'] ?? null)) : null);
    }

    /**
     * An entry's id.
     *
     * @return non-empty-string
     */
    private static function idOf(Entry $entry): string
    {
        $id = $entry->id();

        // Statamic gives every saved entry a text id
        // @pest-mutate-ignore: BooleanAndToBooleanOr
        if ($id && \is_string($id)) {
            return $id;
        }

        throw new RuntimeException('A listing entry has no id.');
    }

    /**
     * The parts of an entry that matching reads: its slug and some of its fields.
     *
     * @param  array<array-key, mixed>  $values
     */
    private static function identity(Entry $entry, array $values, ?EntryData $parent = null): EntryData
    {
        // Matching reads no title
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return new EntryData(Values::str($entry->slug()), '', values: $values, parent: $parent, id: self::idOf($entry));
    }

    /** @return array<string, mixed> */
    private function mappedValues(Entry $entry, mixed ...$handles): array
    {
        $values = [];
        foreach ($handles as $handle) {
            if (\is_string($handle)) {
                $values[$handle] = $entry->get($handle);
            }
        }

        return $values;
    }
}
