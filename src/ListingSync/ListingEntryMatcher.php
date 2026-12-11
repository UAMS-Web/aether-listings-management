<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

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
        private EntrySettings $settings,
        private array $mapping,
        private ?ProviderEligibility $providerEligibility = null,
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
        $owners = $this->silos->owners($account);
        if (count($owners) !== 1) {
            return null;
        }
        [$owner] = $owners;

        // An underscore can belong to either slug. Query all possible splits, then regenerate the code.
        $locationSlugs = [$storeCode];
        $providerSlugs = [];
        $pieces = explode('_', $storeCode);
        for ($split = 1; $split < count($pieces); $split++) {
            $providerSlugs[] = implode('_', array_slice($pieces, 0, $split));
            $locationSlugs[] = implode('_', array_slice($pieces, $split));
        }

        $locations = $this->publishedEntries($this->settings->locationCollection, $locationSlugs);
        $providers = $this->publishedEntries($this->settings->providerCollection, $providerSlugs);
        $providerMapping = Values::arr($this->mapping['provider'] ?? null);
        $matches = [];
        foreach ($locations as $entry) {
            $data = $this->locationData($entry);
            if ($this->mapper->silo($data, $this->silos) !== $owner) {
                continue;
            }

            $id = $entry->id();
            if (! \is_string($id) || $id === '') {
                continue;
            }

            if ($this->silos->account($owner, Kind::Location) === $account && FieldMapper::locationStoreCode($data) === $storeCode) {
                $matches[] = ['locationEntryId' => $id, 'providerEntryId' => null, 'excluded' => $this->mapper->locationExcluded($data)];
            }

            if ($this->silos->account($owner, Kind::Provider) !== $account) {
                continue;
            }

            foreach ($providers as $provider) {
                $person = new EntryData(
                    Values::str($provider->slug()),
                    // Matching reads the slug and exclusion flag, without reading the title.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    '',
                    values: $this->mappedValues($provider, $providerMapping['exclude'] ?? null),
                );
                if (FieldMapper::providerStoreCode($person, $data) !== $storeCode || ! in_array($id, Values::arr($provider->get($this->settings->providerLocationsField)), true)) {
                    continue;
                }

                $providerId = $provider->id();
                if (\is_string($providerId) && $providerId !== '') {
                    $matches[] = [
                        'locationEntryId' => $id,
                        'providerEntryId' => $providerId,
                        'excluded' => $this->mapper->providerExcluded($person, $data) || $this->providerEligibility?->qualifies($provider) === false,
                    ];
                }
            }
        }

        if (count($matches) !== 1 || $matches[0]['excluded']) {
            return null;
        }

        return ['locationEntryId' => $matches[0]['locationEntryId'], 'providerEntryId' => $matches[0]['providerEntryId']];
    }

    /** @param list<string> $slugs
     * @return list<Entry>
     */
    private function publishedEntries(string $collection, array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }

        $entries = [];
        /** @var EntryQueryBuilder $query */
        $query = Entries::query();
        $query->where('collection', $collection);
        $query->whereIn('slug', $slugs);
        $query->whereStatus('published');

        $result = $query->get();
        if (! is_iterable($result)) {
            throw new RuntimeException('The listing entry query did not return entries.');
        }

        foreach ($result as $entry) {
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
        $values = $this->mappedValues($entry, $exclude, $handles['exclude_providers'] ?? null, $handles['brand_query'] ?? null);
        $brandField = Values::str($handles['brand'] ?? null);
        if ($brandField !== '') {
            $reference = $entry->get($brandField);
            $brandId = Values::str(\is_array($reference) ? ($reference[0] ?? null) : $reference);
            $brand = $brandId === '' ? null : Entries::find($brandId);
            $values[$brandField] = $brand instanceof Entry && $brand->collectionHandle() === $this->settings->organizationCollection ? $brand->slug() : null;
        }

        $parentPage = $entry->parent();
        $parent = $parentPage instanceof Page ? $parentPage->entry() : null;

        return new EntryData(
            Values::str($entry->slug()),
            '',
            values: $values,
            parent: $parent instanceof Entry ? new EntryData(Values::str($parent->slug()), '', values: $this->mappedValues($parent, $exclude)) : null,
        );
    }

    /** @return array<string, mixed> */
    private function mappedValues(Entry $entry, mixed ...$handles): array
    {
        $values = [];
        foreach ($handles as $handle) {
            if (\is_string($handle) && $handle !== '') {
                $values[$handle] = $entry->get($handle);
            }
        }

        return $values;
    }
}
