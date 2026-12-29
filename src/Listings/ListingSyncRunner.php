<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Exception;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Outcome;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Sync;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\SyncItem;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * Run one saved entry through the listing sync and keep settled inputs between jobs.
 */
final readonly class ListingSyncRunner
{
    public const string LOCK = 'gbp-listings:sync-write';

    public function __construct(
        private ListingSyncEntries $entries,
        private Client $google,
        private Silos $silos,
        private CreateQuotaStore $quotaStore,
        private ActivityLog $log,
        private OrphanRecords $records,
        private ListingRecords $kept,
    ) {}

    /**
     * Return an absolute retry time for a busy runner or a deferred create.
     *
     * @param  string  $entryId  The entry.
     * @param  bool  $recheck  Whether to check Google even where the inputs are as last settled.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: FalseToTrue
    public function run(string $entryId, bool $recheck = false): ?int
    {
        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            return time() + 15;
        }

        try {
            $entry = Entries::find($entryId);

            return $entry instanceof Entry ? $this->sync($entry, $recheck) : null;
        } finally {
            $lock->release();
        }
    }

    private function sync(Entry $entry, bool $recheck): ?int
    {
        $resume = null;
        $refused = false;
        $waiting = false;

        foreach ($this->write($this->pending([$entry], $this->silos, null, ! $recheck), $this->silos, true) as $step) {
            // One quota defers every create of a run to the same time
            $resume = $step->outcome->resumeAt ?? $resume;
            $refused = $refused || $step->outcome?->retryable === true;
            $waiting = $waiting || $step->waiting;
        }

        if ($refused || $waiting) {
            // Only a refusal by Google counts as backing off, not a listing it has yet to show
            throw new RateLimitedException('Google listing sync will retry after a temporary failure.', refused: $refused);
        }

        return $resume;
    }

    /**
     * Sync entries by hand, giving each listing's step as it is done, so the
     * caller can stop the run. The fingerprint a queued run skips on is neither
     * read nor written. The caller holds the lock.
     *
     * @param  list<Entry>  $entries  The entries.
     * @param  Silos  $silos  The silos, with the modes this run is in.
     * @param  ?string  $silo  The only silo to sync, or null for all.
     * @return Generator<SyncStep>
     */
    public function byHand(array $entries, Silos $silos, ?string $silo): Generator
    {
        yield from $this->write($this->pending($entries, $silos, $silo, false), $silos, false);
    }

    /**
     * The listings to run, each once however many entries ask for it.
     *
     * @param  list<Entry>  $entries  The entries.
     * @param  bool  $settles  Whether listings settled from the same inputs are left out.
     * @return array<string, array{SyncItem, string, Mode, string, string, string}> Item, account group, mode, cache key, fingerprint and entry id.
     */
    private function pending(array $entries, Silos $silos, ?string $only, bool $settles): array
    {
        $pending = [];
        $sources = [];

        foreach ($entries as $entry) {
            // Kept apart from the listings, so a listing can be traced to its entries once they are unpublished or gone
            $sources += $this->entries->rows($entry);

            foreach ($this->entries->items($entry) as $item) {
                // A silo-less item reads as an empty name, whose mode is off
                $silo = Values::str($item->silo);
                $mode = $silos->mode($silo);
                if ($mode === Mode::Off || ($only !== null && $silo !== $only)) {
                    continue;
                }

                $account = $silos->account($silo, $item->kind);
                $key = 'gbp-listings:settled:'.hash('sha256', $account.'/'.$item->storeCode);
                $fingerprint = hash('sha256', json_encode([$account, $item], JSON_THROW_ON_ERROR));
                if ($settles && $mode === Mode::Live && (Values::arr(Cache::get($key))['fingerprint'] ?? null) === $fingerprint) {
                    continue;
                }

                $pending[$key] = [$item, $account, $mode, $key, $fingerprint, Values::str($entry->id())];
            }
        }

        $this->remember($sources);

        return $pending;
    }

    /**
     * Keep where listings come from. A failure to keep them is logged, never thrown into a run.
     *
     * @param  array<string, array{kind: string, silo: ?string, location: string, provider: ?string, slugs: list<string>}>  $sources
     */
    private function remember(array $sources): void
    {
        try {
            $this->records->remember($sources);
        } catch (Exception $exception) {
            Log::error('Listing sources could not be kept.', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Run each pending listing against one read of Google's inventory.
     *
     * @param  array<string, array{SyncItem, string, Mode, string, string, string}>  $pending  As pending() gives them.
     * @param  bool  $settles  Whether a settled write records the fingerprint.
     * @return Generator<SyncStep>
     */
    private function write(array $pending, Silos $silos, bool $settles): Generator
    {
        if ($pending === []) {
            return;
        }

        try {
            $accounts = $this->google->accountGroups();
            $index = ListingIndex::fromClient($this->google, array_keys($accounts));
        } catch (ApiException $apiException) {
            // Nothing was reached, so each listing of the run is left in error. A rate limit is retried, so it is not one
            foreach ($apiException instanceof RateLimitedException ? [] : $pending as [$item, , $mode, , , $entryId]) {
                // A step with an outcome takes its action from it, so whether it waits is never read
                // @pest-mutate-ignore: FalseToTrue
                $this->log->record(new SyncStep($item, $mode, new Outcome($item, $mode, Action::Error, $apiException->getMessage()), null, false), $entryId);
            }

            throw $apiException;
        }
        $quota = new CreateQuota($this->quotaStore, CreateQuota::budgetFrom(config('aether-listings-management.create_budget')));
        $sync = new Sync($this->google, $silos, $index, quota: $quota);

        foreach ($pending as [$item, $account, $mode, $key, $fingerprint, $entryId]) {
            // The name and the wait are kept where a cache clear does not reach them. The fingerprint is not: losing it only costs a check with Google
            // array_intersect_key reads only the keys, so the value given for one changes nothing
            // @pest-mutate-ignore: TrueToFalse
            $state = [...$this->kept->listing($key), ...array_intersect_key(Values::arr(Cache::get($key)), ['fingerprint' => true])];
            $listings = $index->find($item->storeCode);
            $name = Values::str($listings[0]['listing']['name'] ?? null);
            $awaitingInventory = ($state['awaiting_inventory'] ?? false) === true;
            if ($mode === Mode::Live && $awaitingInventory && $listings === [] && isset($accounts[$account])) {
                Log::info('New listing is not yet visible in Google inventory.', ['entry' => $entryId, 'store_code' => $item->storeCode]);

                yield $this->logged(new SyncStep($item, $mode, null, 'New listing is not yet visible in Google inventory', true), $entryId);

                continue;
            }

            if (! isset($accounts[$account])
                || ($listings === [] && isset($state['listing']))
                || ($awaitingInventory && count($listings) === 1 && $name !== ($state['listing'] ?? null))) {
                Log::warning('Listing sync needs review before writing.', ['entry' => $entryId, 'store_code' => $item->storeCode]);

                yield $this->logged(new SyncStep($item, $mode, null, 'Listing sync needs review before writing', false), $entryId);

                continue;
            }

            $photosKey = 'gbp-listings:photos:'.hash('sha256', $name);
            // A listing yet to be created has no name, and nothing is kept under it
            $item = $item->withPhotosSent([$name => $this->kept->photos($photosKey)]);

            // A failed or interrupted live update can leave some changes in Google.
            if ($settles && $mode === Mode::Live && isset($state['fingerprint'])) {
                Cache::forget($key);
            }

            [$outcome] = $sync->run([$item]);
            // A create that is written but not settled failed after Google named the listing
            if ($mode === Mode::Live && $listings === [] && $outcome->written && ! $outcome->isSettled()) {
                // Google accepted the create before a later step failed.
                $this->kept->keepListing($key, ['listing' => $outcome->listingName, 'awaiting_inventory' => true]);
            }

            Log::info('Listing sync outcome.', ['entry' => $entryId, ...$outcome->toArray()]);
            // Photos are only sent to a listing that has a name
            if ($outcome->photosSent !== []) {
                $sentKey = 'gbp-listings:photos:'.hash('sha256', $outcome->listingName);
                $this->kept->keepPhotos($sentKey, self::addresses([...$this->kept->photos($sentKey), ...$outcome->photosSent]));
            }

            if ($mode === Mode::Live && $outcome->isSettled() && $outcome->action !== Action::Skip && $outcome->listingName !== '') {
                // The listing's name is what keeps a second one from being created. By hand, a
                // fingerprint already kept stays as it was
                $previous = isset($state['fingerprint']) ? ['fingerprint' => $state['fingerprint']] : [];
                $kept = $settles ? ['fingerprint' => $fingerprint] : $previous;
                $this->kept->keepListing($key, ['listing' => $outcome->listingName]);
                if ($kept === []) {
                    Cache::forget($key);
                } else {
                    Cache::forever($key, $kept);
                }
            }

            yield $this->logged(new SyncStep($item, $mode, $outcome, null, false), $entryId);
        }
    }

    private function logged(SyncStep $step, string $entryId): SyncStep
    {
        $this->log->record($step, $entryId);

        return $step;
    }

    /**
     * The photo addresses among cached values, each once.
     *
     * @param  array<array-key, mixed>  $values  What the cache holds.
     * @return list<string>
     */
    private static function addresses(array $values): array
    {
        $addresses = [];

        foreach ($values as $value) {
            if (is_string($value) && ! in_array($value, $addresses, true)) {
                $addresses[] = $value;
            }
        }

        return $addresses;
    }
}
