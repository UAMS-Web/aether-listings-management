<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Kind;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingCloser;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Outcome;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Find the listings no published entry stands behind, and close each once it has stayed that way for 14 days.
 *
 * A listing is closed and kept: it stays on the account and can be reopened, and nothing here deletes one.
 * Whether to close is decided by how long the listing has gone without a published entry, so an editor who sets
 * an entry to draft and republishes it soon after closes nothing.
 */
final readonly class OrphanListings
{
    /** The days a listing stays without a published entry before it is closed. */
    public const int DAYS = 14;

    /** The cause that is reported and never closed, until listings are matched by a stored Google location ID. */
    public const string SLUG_CHANGED = 'slug changed';

    /** The cause of a closed listing whose entry is published again, which a person reopens. */
    public const string REPUBLISHED = 'republished';

    public function __construct(
        private OrphanRecords $records,
        private ListingSyncEntries $entries,
        private ContentSettings $content = new ContentSettings,
    ) {}

    /**
     * Judge every listing the sync keeps, and record when each was first seen without a published entry.
     *
     * Listings of entries unpublished before the sync was switched on are taken up here, so their period starts now.
     * A listing Google no longer shows is forgotten.
     *
     * @param  int  $now  A Unix time.
     * @param  ListingIndex  $index  Every listing in the accounts.
     * @return list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}> Oldest first.
     */
    public function check(int $now, ListingIndex $index): array
    {
        $this->takeUp($index);
        $before = $this->records->orphans();
        $listings = $this->records->listings();
        $orphans = [];

        foreach ($listings as $code => $row) {
            if ($index->find($code) === []) {
                $this->records->forget($code);

                continue;
            }

            $was = $before[$code] ?? null;
            $cause = $this->cause($row);

            if ($cause === null) {
                // A closed listing stays in the report until a person reopens it
                if ($was !== null && $was['closed'] !== null) {
                    $orphans[$code] = ['cause' => self::REPUBLISHED, 'since' => $was['since'], 'closed' => $was['closed']];
                }

                continue;
            }

            // The period holds across a change of cause, and starts over after the entry was published
            $continuing = $was !== null && $was['cause'] !== self::REPUBLISHED;
            $orphans[$code] = ['cause' => $cause, 'since' => $continuing ? $was['since'] : $now, 'closed' => $was['closed'] ?? null];
        }

        $this->records->record($orphans);

        return $this->report($now);
    }

    /**
     * The orphans as last recorded, without asking Google, with the days left as of a time.
     *
     * @param  int  $now  A Unix time.
     * @return list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}> Oldest first.
     */
    public function report(int $now): array
    {
        $listings = $this->records->listings();
        $report = [];

        foreach ($this->records->orphans() as $code => $orphan) {
            if (! isset($listings[$code])) {
                continue;
            }

            $report[] = [
                'store_code' => $code,
                'silo' => $listings[$code]['silo'],
                'kind' => $listings[$code]['kind'],
                'cause' => $orphan['cause'],
                'since' => $orphan['since'],
                'days_left' => max(0, self::DAYS - intdiv($now - $orphan['since'], 86400)),
                'closed' => $orphan['closed'],
            ];
        }

        usort($report, static fn (array $a, array $b): int => $a['since'] <=> $b['since']);

        return $report;
    }

    /**
     * Close each listing that has gone 14 days without a published entry, or say what would close in a dry run.
     *
     * @param  int  $now  A Unix time.
     * @param  list<array{store_code: string, silo: ?string, kind: string, cause: string, since: int, days_left: int, closed: ?int}>  $report  As check() gives it.
     * @return list<SyncStep> One step for each listing, as the activity log records it.
     *
     * @throws RateLimitedException Where Google asks to slow down, after the steps so far are logged.
     */
    public function close(int $now, array $report, ListingIndex $index, Silos $silos, ListingCloser $closer, ActivityLog $log): array
    {
        $steps = [];
        $listings = $this->records->listings();

        foreach ($report as $row) {
            if ($row['closed'] !== null || $row['cause'] === self::SLUG_CHANGED || $row['cause'] === self::REPUBLISHED || $row['days_left'] > 0) {
                continue;
            }

            $mode = $silos->mode(Values::str($row['silo']));
            if ($mode === Mode::Off) {
                continue;
            }

            $code = $row['store_code'];
            $item = new SyncItem($code, Kind::from($row['kind']), $row['silo']);
            $found = $index->find($code);
            $listing = $found[0]['listing'] ?? [];
            $name = Values::str($listing['name'] ?? null);

            if (count($found) !== 1 || $name === '') {
                $step = new SyncStep($item, $mode, null, 'Closing needs review: '.count($found).' listings carry this store code', false);
            } elseif (Values::str(Values::arr($listing['openInfo'] ?? null)['status'] ?? null) === 'CLOSED_PERMANENTLY') {
                $this->markClosed($code, $now);
                $step = new SyncStep($item, $mode, new Outcome($item, $mode, Action::Close, 'Already closed on Google', listingName: $name), null, false);
            } elseif ($mode !== Mode::Live) {
                $step = new SyncStep($item, $mode, new Outcome($item, $mode, Action::Close, 'Dry run, no write made'.$silos->capNote($row['silo']).': '.$row['cause'].' for '.self::DAYS.' days', listingName: $name), null, false);
            } else {
                $step = $this->closeOne($item, $mode, $name, $row['cause'], $now, $closer);
            }

            $steps[] = $step;
            $log->record($step, $listings[$code]['provider'] ?? $listings[$code]['location']);

            if ($step->outcome?->retryable === true) {
                throw new RateLimitedException('Google listing closing will retry after a temporary failure.', refused: true);
            }
        }

        return $steps;
    }

    private function closeOne(SyncItem $item, Mode $mode, string $name, string $cause, int $now, ListingCloser $closer): SyncStep
    {
        try {
            $urls = $closer->close($name);
        } catch (ApiException $apiException) {
            return new SyncStep($item, $mode, new Outcome($item, $mode, Action::Error, $apiException->getMessage(), listingName: $name, retryable: $apiException instanceof RateLimitedException), null, false);
        }

        $this->markClosed($item->storeCode, $now);

        return new SyncStep($item, $mode, new Outcome($item, $mode, Action::Close, 'Closed after '.self::DAYS.' days: '.$cause, attributes: $urls, listingName: $name, written: true), null, false);
    }

    private function markClosed(string $code, int $now): void
    {
        $orphans = $this->records->orphans();
        $orphans[$code] = [...$orphans[$code], 'closed' => $now];
        $this->records->record($orphans);
    }

    /**
     * Keep where the listings of unpublished entries come from, for those Google shows.
     */
    private function takeUp(ListingIndex $index): void
    {
        $rows = [];

        foreach ($this->entries->unpublished() as $entry) {
            foreach ($this->entries->rows($entry) as $code => $row) {
                if ($index->find($code) !== []) {
                    $rows[$code] = $row;
                }
            }
        }

        if ($rows !== []) {
            $this->records->remember($rows);
        }
    }

    /**
     * Why no published entry stands behind a listing, or null where one does.
     *
     * @param  array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}  $row
     */
    private function cause(array $row): ?string
    {
        // `find()` answers with the contract, narrowed to the class the status is read from
        $found = Entries::find($row['location']);
        // @pest-mutate-ignore: InstanceOfToTrue
        $location = $found instanceof Entry ? $found : null;
        $found = $row['provider'] === null ? null : Entries::find($row['provider']);
        // @pest-mutate-ignore: InstanceOfToTrue
        $provider = $found instanceof Entry ? $found : null;

        foreach ([$location, $provider] as $entry) {
            if ($entry instanceof Entry && $entry->status() !== 'published') {
                return 'unpublished';
            }
        }

        if (! $location instanceof Entry || ($row['provider'] !== null && ! $provider instanceof Entry)) {
            return 'deleted';
        }

        if ($provider instanceof Entry && ! in_array($row['location'], Values::arr($provider->get($this->content->providerLocations)), true)) {
            return 'association removed';
        }

        return $this->entries->slugs($location, $provider) !== $row['slugs'] ? self::SLUG_CHANGED : null;
    }
}
