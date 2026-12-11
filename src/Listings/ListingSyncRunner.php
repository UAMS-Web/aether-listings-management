<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Sync;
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
    ) {}

    /** Return an absolute retry time for a busy runner or a deferred create. */
    public function run(string $entryId): ?int
    {
        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            return time() + 15;
        }

        try {
            $entry = Entries::find($entryId);

            return $entry instanceof Entry ? $this->sync($entryId, $entry) : null;
        } finally {
            $lock->release();
        }
    }

    private function sync(string $entryId, Entry $entry): ?int
    {
        $pending = [];
        foreach ($this->entries->items($entry) as $item) {
            // A silo-less item reads as an empty name, whose mode is off
            $silo = Values::str($item->silo);
            $mode = $this->silos->mode($silo);
            if ($mode === Mode::Off) {
                continue;
            }

            $account = $this->silos->account($silo, $item->kind);
            $key = 'gbp-listings:settled:'.hash('sha256', $account.'/'.$item->storeCode);
            $fingerprint = hash('sha256', json_encode([$account, $item], JSON_THROW_ON_ERROR));
            $state = Values::arr(Cache::get($key));
            if ($mode === Mode::Live && ($state['fingerprint'] ?? null) === $fingerprint) {
                continue;
            }

            $pending[] = [$item, $account, $mode, $key, $fingerprint, $state];
        }

        if ($pending === []) {
            return null;
        }

        $accounts = $this->google->accountGroups();
        $index = ListingIndex::fromClient($this->google, array_keys($accounts));
        $configuredBudget = config('aether-listings-management.create_budget');
        $quota = new CreateQuota($this->quotaStore, is_numeric($configuredBudget) ? (int) $configuredBudget : CreateQuota::DEFAULT_BUDGET);
        $sync = new Sync($this->google, $this->silos, $index, quota: $quota);

        $resume = null;
        $retry = false;
        foreach ($pending as [$item, $account, $mode, $key, $fingerprint, $state]) {
            $listings = $index->find($item->storeCode);
            $name = Values::str($listings[0]['listing']['name'] ?? null);
            $awaitingInventory = ($state['awaiting_inventory'] ?? false) === true;
            if ($mode === Mode::Live && $awaitingInventory && $listings === [] && isset($accounts[$account])) {
                Log::info('New listing is not yet visible in Google inventory.', ['entry' => $entryId, 'store_code' => $item->storeCode]);
                $retry = true;

                continue;
            }

            if (! isset($accounts[$account])
                || ($listings === [] && isset($state['listing']))
                || ($awaitingInventory && count($listings) === 1 && $name !== ($state['listing'] ?? null))) {
                Log::warning('Listing sync needs review before writing.', ['entry' => $entryId, 'store_code' => $item->storeCode]);

                continue;
            }

            $photosKey = 'gbp-listings:photos:'.hash('sha256', $name);
            // A listing yet to be created has no name, and nothing is kept under it
            $item = $item->withPhotosSent([$name => self::addresses(Values::arr(Cache::get($photosKey)))]);

            // A failed or interrupted live update can leave some changes in Google.
            if ($mode === Mode::Live && isset($state['fingerprint'])) {
                unset($state['fingerprint']);
                Cache::forever($key, $state);
            }

            [$outcome] = $sync->run([$item]);
            // A create that is written but not settled failed after Google named the listing
            if ($mode === Mode::Live && $listings === [] && $outcome->written && ! $outcome->isSettled()) {
                // Google accepted the create before a later step failed.
                Cache::forever($key, ['listing' => $outcome->listingName, 'awaiting_inventory' => true]);
            }

            Log::info('Listing sync outcome.', ['entry' => $entryId, ...$outcome->toArray()]);
            // Photos are only sent to a listing that has a name
            if ($outcome->photosSent !== []) {
                $sentKey = 'gbp-listings:photos:'.hash('sha256', $outcome->listingName);
                Cache::forever($sentKey, self::addresses([...Values::arr(Cache::get($sentKey)), ...$outcome->photosSent]));
            }

            // One quota defers every create of a run to the same time
            $resume = $outcome->resumeAt ?? $resume;

            $retry = $retry || $outcome->retryable;
            if ($mode === Mode::Live && $outcome->isSettled() && $outcome->action !== Action::Skip && $outcome->listingName !== '') {
                Cache::forever($key, ['fingerprint' => $fingerprint, 'listing' => $outcome->listingName]);
            }
        }

        if ($retry) {
            throw new RateLimitedException('Google listing sync will retry after a temporary failure.');
        }

        return $resume;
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
