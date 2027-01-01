<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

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
    /**
     * @param  array<array-key, mixed>  $mapping  The listing add-on's field mapping.
     * @param  ?SpecialHoursSource  $specialHours  The host's merged special hours, or null to leave those on Google as they are.
     */
    public function __construct(
        private ListingEntryMatcher $matcher,
        private FieldMapper $mapper,
        private Silos $silos,
        private array $mapping,
        private ?SpecialHoursSource $specialHours = null,
        private ContentSettings $content = new ContentSettings,
    ) {}

    /** Whether the entry is a published location or provider. */
    public function takes(Entry $entry): bool
    {
        return in_array($entry->collectionHandle(), [$this->content->locations, $this->content->providers], true) && $entry->status() === 'published';
    }

    /** @return list<Entry> Every published location, then every published provider. */
    public function all(): array
    {
        return [...$this->published($this->content->locations), ...$this->published($this->content->providers)];
    }

    /** @return list<SyncItem> */
    public function items(Entry $entry): array
    {
        $items = $this->listings($entry);

        // With no source the field is left out: an empty one would clear the hours on Google
        return $this->specialHours instanceof SpecialHoursSource
            ? $items
            : array_map(static fn (SyncItem $item): SyncItem => $item->withoutField('specialHours'), $items);
    }

    /** @return list<SyncItem> */
    private function listings(Entry $entry): array
    {
        if ($entry->status() !== 'published') {
            return [];
        }

        $items = [];
        if ($entry->collectionHandle() === $this->content->locations) {
            // A child location takes its address from its parent, so the parent's run covers it and the providers there
            foreach ([$entry, ...$this->childLocations($entry)] as $location) {
                array_push($items, ...$this->locationListings($location));
            }

            return $items;
        }

        if ($entry->collectionHandle() !== $this->content->providers) {
            return [];
        }

        foreach (array_unique(array_filter(Values::arr($entry->get($this->content->providerLocations)), is_string(...))) as $id) {
            $location = Entries::find($id);
            if ($location instanceof Entry && $location->collectionHandle() === $this->content->locations && $location->status() === 'published') {
                $item = $this->providerItem($entry, $location, true);
                $resolved = $item instanceof SyncItem ? $this->resolved($item, $location, $entry) : null;
                if ($resolved instanceof SyncItem) {
                    $items[] = $resolved;
                }
            }
        }

        return $items;
    }

    /**
     * Where each listing of an entry comes from, kept so a listing can still be traced to its entries once they are
     * unpublished, changed or deleted. Unlike items(), it asks nothing of the entry's status or of the matcher.
     *
     * @return array<string, array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}> Store code => its source.
     */
    public function rows(Entry $entry): array
    {
        $rows = [];

        if ($entry->collectionHandle() === $this->content->locations) {
            // Children of a location that is not published are published or not on their own
            foreach ([$entry, ...($entry->status() === 'published' ? $this->childLocations($entry) : [])] as $location) {
                $item = $this->mapper->locationItem($this->data($location, Kind::Location), $this->silos);
                $rows[$item->storeCode] = $this->row($item, $location, null);

                foreach ($this->providersAt(Values::str($location->id())) as $provider) {
                    $item = $this->providerItem($provider, $location, false);
                    if ($item instanceof SyncItem) {
                        $rows[$item->storeCode] = $this->row($item, $location, $provider);
                    }
                }
            }
        } elseif ($entry->collectionHandle() === $this->content->providers) {
            foreach (Values::arr($entry->get($this->content->providerLocations)) as $id) {
                $location = is_string($id) ? Entries::find($id) : null;
                if ($location instanceof Entry && $location->collectionHandle() === $this->content->locations) {
                    $item = $this->providerItem($entry, $location, false);
                    if ($item instanceof SyncItem) {
                        $rows[$item->storeCode] = $this->row($item, $location, $entry);
                    }
                }
            }
        }

        // A duplicated entry holds its original's post ID. An unpublished copy must not take over the code of a
        // published entry's listing, which would then be judged by the copy and closed
        if ($entry->status() !== 'published') {
            foreach ($rows as $code => $row) {
                if (str_starts_with($code, FieldMapper::ID_CODE_PREFIX) && $this->matcher->claims($this->silos->account((string) $row['silo'], Kind::from($row['kind'])), $code) !== []) {
                    unset($rows[$code]);
                }
            }
        }

        return $rows;
    }

    /** @return list<Entry> Every location and provider that is not published. */
    public function unpublished(): array
    {
        $entries = [];
        foreach ([$this->content->locations, $this->content->providers] as $collection) {
            /** @var EntryQueryBuilder $query */
            $query = Entries::query();
            $query->where('collection', $collection);
            $rows = $query->get();

            foreach (is_iterable($rows) ? $rows : [] as $entry) {
                // Narrows the query's untyped rows for static analysis; the query returns only entries
                // @pest-mutate-ignore: InstanceOfToTrue
                if ($entry instanceof Entry && $entry->status() !== 'published') {
                    $entries[] = $entry;
                }
            }
        }

        return $entries;
    }

    /**
     * The slugs a listing's store code is made from.
     *
     * @return list<string> The location's, its parent's and the provider's, each empty where there is none.
     */
    public function slugs(Entry $location, ?Entry $provider): array
    {
        $parent = $location->parent();
        $parentEntry = $parent instanceof Page ? $parent->entry() : null;

        return [Values::str($location->slug()), $parentEntry instanceof Entry ? Values::str($parentEntry->slug()) : '', $provider instanceof Entry ? Values::str($provider->slug()) : ''];
    }

    /** @return array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>} */
    private function row(SyncItem $item, Entry $location, ?Entry $provider): array
    {
        return [
            'kind' => $item->kind->value,
            'silo' => $item->silo,
            'location' => Values::str($location->id()),
            'provider' => $provider instanceof Entry ? Values::str($provider->id()) : null,
            'slugs' => $this->slugs($location, $provider),
        ];
    }

    /**
     * The listings of one location: its own, then those of the providers there.
     *
     * @return array<int, SyncItem>
     */
    private function locationListings(Entry $entry): array
    {
        $items = [];
        $location = $this->resolved($this->mapper->locationItem($this->data($entry, Kind::Location), $this->silos), $entry);
        if ($location instanceof SyncItem) {
            $items[] = $location;
        }

        foreach ($this->providersAt(Values::str($entry->id())) as $provider) {
            $item = $this->providerItem($provider, $entry, true);
            $resolved = $item instanceof SyncItem ? $this->resolved($item, $entry, $provider) : null;
            if ($resolved instanceof SyncItem) {
                $items[] = $resolved;
            }
        }

        return $items;
    }

    /**
     * The locations below a location in its structure, at any depth. One that is not published gives no listing, as the matcher finds no published entry for it.
     *
     * @return list<Entry>
     */
    private function childLocations(Entry $entry): array
    {
        $page = $entry->page();
        if (! $page instanceof Page) {
            return [];
        }

        $pages = $page->flattenedPages();
        $children = [];
        foreach (is_iterable($pages) ? $pages : [] as $child) {
            // A structure holds only its own collection's entries, and Statamic's pages are untyped, so the checks narrow the types
            // @pest-mutate-ignore: InstanceOfToTrue
            $location = $child instanceof Page ? $child->entry() : null;
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($location instanceof Entry) {
                $children[] = $location;
            }
        }

        return $children;
    }

    /**
     * The item as the sync takes it: as it is where one published entry claims its code, marked for review where
     * several claim an ID-based one, and none where no entry does or the item is excluded.
     */
    private function resolved(SyncItem $item, Entry $location, ?Entry $person = null): ?SyncItem
    {
        if ($this->matches($item, $location, $person)) {
            return $item;
        }

        if ($item->excluded || $item->silo === null || ! str_starts_with($item->storeCode, FieldMapper::ID_CODE_PREFIX)) {
            return null;
        }

        // A duplicated entry holds its original's post ID, so both make the code and the listing has no single owner
        $claims = $this->matcher->claims($this->silos->account($item->silo, $item->kind), $item->storeCode);
        if (count($claims) < 2) {
            return null;
        }

        $names = array_map(fn (array $claim): string => $this->claimant($claim['locationEntryId'], $claim['providerEntryId']), $claims);

        return $item->withReviewReason('Store code '.$item->storeCode.' is claimed by '.count($claims).' published entries ('.implode(', ', $names).'), so the listing is not synced. Clear the wordpress_source field on the copy, or unpublish it');
    }

    /** Name an entry that claims a code by its collection, slug and ID, and the location it is at for a provider. */
    private function claimant(string $location, ?string $provider): string
    {
        $describe = static function (string $id): string {
            $entry = Entries::find($id);

            // The matcher reads these ids from entries it just loaded, so the lookup always finds one; the id is the fallback for a type the lookup cannot narrow
            // owner: @joshdaugherty, review: 2027-01-30
            // @pest-mutate-ignore: InstanceOfToTrue
            return $entry instanceof Entry ? Values::str($entry->collectionHandle()).'/'.Values::str($entry->slug()).' '.$id : $id;
        };

        return $provider === null ? $describe($location) : $describe($provider).' at '.$describe($location);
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
        return $this->published($this->content->providers, $id);
    }

    /**
     * A collection's published entries.
     *
     * @param  string  $collection  The collection.
     * @param  ?string  $location  Keep only the entries that list this location.
     * @return list<Entry>
     */
    private function published(string $collection, ?string $location = null): array
    {
        /** @var EntryQueryBuilder $query */
        $query = Entries::query();
        $query->where('collection', $collection);
        $query->whereStatus('published');

        if ($location !== null) {
            $query->whereJsonContains($this->content->providerLocations, $location);
        }

        $rows = $query->get();

        $entries = [];
        if (is_iterable($rows)) {
            foreach ($rows as $entry) {
                // The query returns entries only; the check narrows the type
                // @pest-mutate-ignore: InstanceOfToTrue
                if ($entry instanceof Entry) {
                    $entries[] = $entry;
                }
            }
        }

        return $entries;
    }

    private function providerItem(Entry $person, Entry $location, bool $warn): ?SyncItem
    {
        $site = Site::get($this->content->publicSite);
        $base = $site instanceof StatamicSite ? Values::str($site->absoluteUrl()) : '';
        $slug = Values::str($person->slug());
        if ($base === '' || $slug === '') {
            return null;
        }

        $locationData = $this->data($location, Kind::Location);
        $silo = $this->mapper->silo($locationData, $this->silos);
        if ($silo !== null && $this->silos->mode($silo) === Mode::Live && rtrim($base, '/') !== rtrim($this->content->productionRoot, '/')) {
            if ($warn) {
                Log::warning('Provider listing sync needs the public site at its production address.', ['entry' => $person->id()]);
            }

            return null;
        }

        $profile = $this->data($person, Kind::Provider, rtrim($base, '/').'/provider/'.rawurlencode($slug));

        return $this->mapper->providerItems($profile, [$locationData], $this->silos)[0] ?? null;
    }

    private function data(Entry $entry, Kind $kind, ?string $website = null): EntryData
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

        $parent = $kind === Kind::Location ? $entry->parent() : null;
        $parentEntry = $parent instanceof Page ? $parent->entry() : null;

        return new EntryData(
            Values::str($entry->slug()),
            Values::str($entry->get('title')),
            $website ?? Values::str($entry->absoluteUrl()),
            array_replace($values, $identity->values ?? []),
            $parentEntry instanceof Entry ? $this->data($parentEntry, Kind::Location) : null,
            Values::str($entry->id()),
        );
    }

    private function value(Entry $entry, string $role, string $handle): mixed
    {
        $raw = $entry->get($handle);
        if ($role === 'special_hours') {
            return $this->specialHours?->rowsFor($entry, $raw);
        }

        if (in_array($role, ['name', 'short_name'], true)) {
            $name = $entry->value($handle);

            return \is_array($name) ? ($name['text'] ?? null) : $name;
        }

        if (str_starts_with($handle, 'resolved_')) {
            return $entry->value($handle);
        }

        $isPhoto = in_array($role, ['cover_photo', 'other_photos', 'wayfinding_photo'], true);
        if ((! $isPhoto && $role !== 'categories') || ($isPhoto && FieldList::of($raw) === [])) {
            return $raw;
        }

        $augmented = $entry->augmentedValue($handle);
        // Statamic returns a Value here; the check narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $value = $augmented instanceof Value ? $augmented->value() : $raw;
        if ($role === 'categories') {
            // Where nothing augments, the stored names stand
            $terms = FieldList::of($value) ?: FieldList::of($raw);

            return array_map(static function (mixed $term): array {
                $localized = $term instanceof Term ? $term->inDefaultLocale() : $term;

                return $localized instanceof LocalizedTerm
                    ? ['gcid' => $localized->get('gcid'), 'title' => $localized->get('title')]
                    : ['title' => Values::str($term)];
            }, $terms);
        }

        $urls = [];

        foreach (FieldList::of($value) as $asset) {
            if ($asset instanceof Asset) {
                $urls[] = Values::str($asset->absoluteUrl());
            }
        }

        return $urls;
    }
}
