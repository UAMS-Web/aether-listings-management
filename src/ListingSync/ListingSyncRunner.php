<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\ListingSync;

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
            if ($item->silo === null) {
                // ListingSyncEntries has already rejected every item without a silo.
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $mode = $this->silos->mode($item->silo);
            if ($mode === Mode::Off) {
                continue;
            }

            $account = $this->silos->account($item->silo, $item->kind);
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
            if ($name !== '') {
                // The photo lookup uses the addresses as a set. Reset the keys to keep a list.
                // @pest-mutate-ignore: UnwrapArrayValues
                $sent = array_values(array_filter(Values::arr(Cache::get($photosKey)), is_string(...)));
                $item = $item->withPhotosSent([$name => $sent]);
            }

            // A failed or interrupted live update can leave some changes in Google.
            if ($mode === Mode::Live && isset($state['fingerprint'])) {
                unset($state['fingerprint']);
                Cache::forever($key, $state);
            }

            [$outcome] = $sync->run([$item]);
            // A partial create is reported as written only after an attribute or photo request against its name fails.
            if ($mode === Mode::Live && $listings === [] && $outcome->written && ! $outcome->isSettled()) {
                // Google accepted the create before a later step failed.
                Cache::forever($key, ['listing' => $outcome->listingName, 'awaiting_inventory' => true]);
            }

            Log::info('Listing sync outcome.', ['entry' => $entryId, ...$outcome->toArray()]);
            // A photo can only be accepted when Sync has a named listing to send it to.
            if ($outcome->photosSent !== []) {
                $sentKey = 'gbp-listings:photos:'.hash('sha256', $outcome->listingName);
                $sent = [...Values::arr(Cache::get($sentKey)), ...$outcome->photosSent];
                Cache::forever($sentKey, array_values(array_unique(array_filter($sent, is_string(...)))));
            }

            if ($outcome->resumeAt !== null) {
                $resume = $resume === null ? $outcome->resumeAt : min($resume, $outcome->resumeAt);
            }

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
}
