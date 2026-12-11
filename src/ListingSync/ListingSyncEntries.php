<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site;
use Statamic\Fields\Value;
use Statamic\Sites\Site as StatamicSite;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\Page;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\EntryData;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\FieldMapper;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Prepare a saved entry's listings using the same identity data as review intake.
 */
final readonly class ListingSyncEntries
{
    /** @param array<array-key, mixed> $mapping The listing add-on's field mapping. */
    public function __construct(
        private ListingEntryMatcher $matcher,
        private FieldMapper $mapper,
        private Silos $silos,
        private EntrySettings $settings,
        private ListNormalizer $lists,
        private array $mapping,
        private ?SpecialHoursSource $specialHours = null,
    ) {}

    /** @return list<SyncItem> */
    public function items(Entry $entry): array
    {
        if ($entry->status() !== 'published') {
            return [];
        }

        $items = [];
        if ($entry->collectionHandle() === $this->settings->locationCollection) {
            $items[] = $this->mapper->locationItem($this->locationData($entry), $this->silos);
            $entryId = $entry->id();
            if (! \is_string($entryId)) {
                return [];
            }

            $related = $this->providersAt($entryId);
            foreach ($related as $provider) {
                $item = $this->providerItem($provider, $entry);
                if ($item instanceof SyncItem && $this->matches($item, $entry, $provider)) {
                    $items[] = $item;
                }
            }

            return array_values(array_filter($items, fn (SyncItem $item): bool => $item->kind === Kind::Provider || $this->matches($item, $entry)));
        }

        if ($entry->collectionHandle() !== $this->settings->providerCollection) {
            return [];
        }

        foreach (array_unique(array_filter(Values::arr($entry->get($this->settings->providerLocationsField)), is_string(...))) as $id) {
            $location = Entries::find($id);
            if ($location instanceof Entry && $location->collectionHandle() === $this->settings->locationCollection && $location->status() === 'published') {
                $item = $this->providerItem($entry, $location);
                if ($item instanceof SyncItem && $this->matches($item, $location, $entry)) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    private function matches(SyncItem $item, Entry $location, ?Entry $person = null): bool
    {
        if ($item->excluded || $item->silo === null) {
            return false;
        }

        $entryIds = $this->matcher->matchContent($this->silos->account($item->silo, $item->kind), $item->storeCode);

        return $entryIds !== null && $entryIds['locationEntryId'] === $location->id() && $entryIds['providerEntryId'] === $person?->id();
    }

    /** @return list<Entry> */
    private function providersAt(string $id): array
    {
        /** @var EntryQueryBuilder $query */
        $query = Entries::query();
        $query->where('collection', $this->settings->providerCollection);
        $query->whereStatus('published');
        $query->whereJsonContains($this->settings->providerLocationsField, $id);

        $rows = $query->get();

        $providers = [];
        if (is_iterable($rows)) {
            foreach ($rows as $entry) {
                if ($entry instanceof Entry) {
                    $providers[] = $entry;
                }
            }
        }

        return $providers;
    }

    private function providerItem(Entry $person, Entry $location): ?SyncItem
    {
        $site = Site::get($this->settings->publicSite);
        $base = $site instanceof StatamicSite ? Values::str($site->absoluteUrl()) : '';
        $slug = Values::str($person->slug());
        if ($base === '' || $slug === '') {
            return null;
        }

        $locationData = $this->locationData($location);
        $silo = $this->mapper->silo($locationData, $this->silos);
        if ($silo !== null && $this->silos->mode($silo) === Mode::Live && rtrim($base, '/') !== $this->settings->publicRoot) {
            Log::warning('Provider listing sync needs the configured public root.', ['entry' => $person->id()]);

            return null;
        }

        $profile = $this->data($person, Kind::Provider, rtrim($base, '/').'/provider/'.rawurlencode($slug));

        return $this->mapper->providerItems($profile, [$locationData], $this->silos)[0] ?? null;
    }

    /** Only the immediate parent supplies inherited listing fields. */
    private function locationData(Entry $entry): EntryData
    {
        $page = $entry->parent();
        $parent = $page instanceof Page ? $page->entry() : null;
        $parentData = $parent instanceof Entry ? $this->data($parent, Kind::Location) : null;

        return $this->data($entry, Kind::Location, parent: $parentData);
    }

    private function data(Entry $entry, Kind $kind, ?string $website = null, ?EntryData $parent = null): EntryData
    {
        $identity = $kind === Kind::Location ? $this->matcher->locationData($entry) : null;
        $handles = Values::arr($this->mapping[$kind->value] ?? null);
        $values = [];
        foreach ($handles as $role => $handle) {
            if (\is_string($handle) && $handle !== '') {
                $values[$handle] = $this->value($entry, (string) $role, $handle);
            } elseif (\is_array($handle)) {
                foreach (array_keys($handle) as $key) {
                    $field = array_is_list($handle) ? $handle[$key] : $key;
                    if (\is_string($field)) {
                        $values[$field] = $entry->get($field);
                    }
                }
            }
        }

        return new EntryData(
            Values::str($entry->slug()),
            Values::str($entry->get('title')),
            $website ?? Values::str($entry->absoluteUrl()),
            array_replace($values, $identity->values ?? []),
            $parent,
        );
    }

    private function value(Entry $entry, string $role, string $handle): mixed
    {
        $raw = $entry->get($handle);
        if ($role === 'special_hours') {
            return $this->specialHours?->forLocation($entry);
        }

        if (in_array($role, ['name', 'short_name'], true)) {
            $name = $entry->value($handle);

            return \is_array($name) ? ($name['text'] ?? null) : $name;
        }

        if (str_starts_with($handle, 'resolved_')) {
            return $entry->value($handle);
        }

        $isPhoto = in_array($role, ['cover_photo', 'other_photos', 'wayfinding_photo'], true);
        if ((! $isPhoto && $role !== 'categories') || ($isPhoto && $this->lists->normalize($raw) === [])) {
            return $raw;
        }

        $augmented = $entry->augmentedValue($handle);
        $value = $augmented instanceof Value ? $augmented->value() : $raw;
        if ($role === 'categories') {
            $terms = $this->lists->normalize($value);
            if ($terms === [] && $this->lists->normalize($raw) !== []) {
                $terms = $this->lists->normalize($raw);
            }

            return array_map(static function (mixed $term): array {
                $localized = $term instanceof Term ? $term->inDefaultLocale() : $term;

                return $localized instanceof LocalizedTerm
                    ? ['gcid' => $localized->get('gcid'), 'title' => $localized->get('title')]
                    : ['title' => Values::str($term)];
            }, $terms);
        }

        $addresses = [];
        foreach ($this->lists->normalize($value) as $asset) {
            if ($asset instanceof Asset) {
                $addresses[] = Values::str($asset->absoluteUrl());
            }
        }

        // FieldMapper drops assets whose public address is empty.
        return $addresses;
    }
}
