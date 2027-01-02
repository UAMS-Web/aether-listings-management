<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use Closure;

/**
 * The update, create, review and skip decisions, carried out where the silo is live.
 *
 * Each item's store code is looked up in an index of every listing the
 * credentials can see. The sync writes only to a listing in the account group
 * its silo keeps that kind in, never creates a listing whose store code exists
 * anywhere, sends a store code found on two listings or in another group to
 * review, and never deletes. A listing it creates or updates is also sent each
 * photo whose address has not been sent to that listing before; a photo is only
 * ever added, never replaced or removed. A store code longer than Google allows
 * goes to review without a call. Creates stop at the daily budget and pause
 * after a per-day 429 until the next Pacific midnight, deferred rather than
 * failed; updates go on. A silo that is not live decides and reports the
 * same way and sends nothing. The client, the silos, the index and the create
 * quota are injected, so none of it needs the framework or the network.
 */
final class Sync
{
    /** The fields a listing cannot be created without. */
    public const array REQUIRED_FOR_CREATE = ['title', 'storefrontAddress', 'categories'];

    /** The longest store code Google takes, in characters. */
    public const int STORE_CODE_LIMIT = 64;

    /** The daily create limit and budget. */
    private readonly CreateQuota $quota;

    /**
     * @param  Client  $client  The Business Profile client.
     * @param  Silos  $silos  The silos and their modes.
     * @param  ListingIndex  $index  Every listing the credentials can see.
     * @param  ?Closure(Outcome): void  $logger  Receives each outcome, except an off silo's skip, which says nothing the settings do not.
     * @param  ?string  $today  Today, `YYYY-MM-DD`, for comparing special hours; by default today in SpecialHours::TIMEZONE.
     * @param  ?CreateQuota  $quota  The daily create limit and budget; by default the default budget, kept for this run only.
     */
    public function __construct(private readonly Client $client, private readonly Silos $silos, private readonly ListingIndex $index, private readonly ?Closure $logger = null, private readonly ?string $today = null, ?CreateQuota $quota = null)
    {
        $this->quota = $quota ?? new CreateQuota(new InMemoryCreateQuotaStore);
    }

    /**
     * Decide and, where the silo is live, carry out one action per item.
     *
     * @param  list<SyncItem>  $items  The listings the content asks for.
     * @return list<Outcome> One outcome per item, in item order.
     */
    public function run(array $items): array
    {
        $outcomes = [];

        foreach ($items as $item) {
            $outcome = $this->handle($item);
            $outcomes[] = $outcome;

            // An off silo's skip stays out of the log, so it cannot fill it or clear an entry needing attention
            $silent = ! $item->excluded && $item->silo !== null && $this->silos->has($item->silo) && $this->silos->mode($item->silo) === Mode::Off;
            if (! $silent && $this->logger instanceof Closure) {
                ($this->logger)($outcome);
            }
        }

        return $outcomes;
    }

    /**
     * Decide one item.
     *
     * @param  SyncItem  $item  The item.
     */
    private function handle(SyncItem $item): Outcome
    {
        // An excluded item is never looked up, so an existing listing is left alone too
        if ($item->excluded) {
            return new Outcome($item, Mode::Off, Action::Skip, 'Excluded from Google Business Profile by the content');
        }

        if ($item->silo === null || ! $this->silos->has($item->silo)) {
            return new Outcome($item, Mode::Off, Action::Skip, "No silo for this location's brand");
        }

        $mode = $this->silos->mode($item->silo);
        if ($mode === Mode::Off) {
            return new Outcome($item, $mode, Action::Skip, 'Silo '.$item->silo.' is off');
        }

        $account = $this->silos->account($item->silo, $item->kind);
        if ($account === '') {
            return new Outcome($item, $mode, Action::Skip, 'Silo '.$item->silo.' has no '.$item->kind->value.' account group');
        }

        // Content Google would refuse, or take only in part, is never sent: the reason is the outcome
        if ($item->skipReason !== null) {
            return new Outcome($item, $mode, Action::Skip, $item->skipReason);
        }

        // Content that needs a person before anything is sent is the outcome too
        if ($item->reviewReason !== null) {
            return new Outcome($item, $mode, Action::Review, $item->reviewReason);
        }

        // Google refuses a store code over its limit, so a person shortens it before anything is sent
        $length = mb_strlen($item->storeCode, 'UTF-8');
        if ($length > self::STORE_CODE_LIMIT) {
            return new Outcome($item, $mode, Action::Review, 'Store code '.$item->storeCode.' is '.$length.' characters, over the '.self::STORE_CODE_LIMIT.' Google allows');
        }

        // The store code is the key: none anywhere is a create, two is for a person to sort out
        $found = $this->index->find($item->storeCode);

        if ($found === []) {
            return $this->create($item, $mode, $account);
        }

        if (count($found) > 1) {
            return new Outcome($item, $mode, Action::Review, 'Store code is on '.count($found).' listings');
        }

        $match = $found[0];

        // A listing outside this silo's group for the kind is never written, whoever owns it
        if ($match['account'] !== $account) {
            $owner = $this->silos->owner($match['account']);
            $reason = match (true) {
                $owner === $item->silo => "Listing is in this silo's other group (".$match['account'].')',
                $owner !== null => "Listing is in another silo's group (".$owner.')',
                default => 'Listing is parked in '.$match['account'],
            };

            return new Outcome($item, $mode, Action::Review, $reason);
        }

        return $this->update($item, $mode, $match['listing'], $account);
    }

    /**
     * Update a matched listing where it differs from the content.
     *
     * @param  SyncItem  $item  The item.
     * @param  Mode  $mode  The silo's mode, dry run or live.
     * @param  array<array-key, mixed>  $listing  The matched listing.
     * @param  string  $account  The account group the listing is in.
     */
    private function update(SyncItem $item, Mode $mode, array $listing, string $account): Outcome
    {
        $name = Values::str($listing['name'] ?? null);

        // A listing created earlier in this run without a name cannot be addressed, and must not be created again
        if ($name === '') {
            return new Outcome($item, $mode, Action::Review, 'Store code is on a listing Google created without a name');
        }

        $today = $this->today ?? SpecialHours::today();
        $changed = ListingDiff::changedFields($item->fields, $listing, $today);

        // Read the live attributes only when the content states some, so a provider item costs no call
        $skipped = [];

        try {
            $attributes = $item->attributes === [] ? [] : ListingDiff::changedAttributes($item->attributes, $this->client->attributes($name));
            $attributes = $this->acceptedAttributes($attributes, $name, $skipped);
        } catch (ApiException $apiException) {
            return $this->failure($item, $mode, $apiException, $name);
        }

        // A photo goes only when its address is new for this listing, so an unchanged image makes no call
        $photos = Photo::toSend($item->photos, $item->photosSentTo($name));

        if ($changed === [] && $attributes === [] && $photos === []) {
            return new Outcome($item, $mode, Action::Noop, 'Listing already matches', listingName: $name);
        }

        $fields = array_keys($changed);
        $attributeNames = array_keys($attributes);
        $urls = Photo::urls($photos);

        // Name the dates whose special hours on the listing a write replaces, so hand-kept hours are seen before they go
        $replaced = ListingDiff::replacedSpecialDates($changed, $listing, $today);
        $note = $replaced === [] ? '' : "; replaces the listing's special hours on ".implode(', ', $replaced);

        if ($mode !== Mode::Live) {
            return new Outcome($item, $mode, Action::Update, 'Dry run, no write made'.$this->silos->capNote($item->silo).$note, $fields, $attributeNames, $name, photos: $urls, attributesSkipped: $skipped);
        }

        // Whether the fields went through, so a failure writing the attributes after them still reports a write
        $patched = false;

        try {
            if ($changed !== []) {
                $this->client->patch($name, $changed, ListingDiff::updateMask($changed));
                $patched = true;
            }

            if ($attributes !== []) {
                $this->client->updateAttributes($name, $attributes);
            }
        } catch (ApiException $apiException) {
            return $this->failure($item, $mode, $apiException, $name, $fields, $attributeNames, $patched, $urls, attributesSkipped: $skipped);
        }

        $wrote = $changed !== [] || $attributes !== [];
        [$sent, $refused, $present] = $this->sendPhotos($account, $name, $photos, true);

        if ($refused instanceof ApiException) {
            return $this->failure($item, $mode, $refused, $name, $fields, $attributeNames, $wrote || $sent !== [], $urls, $sent, $skipped, $present);
        }

        return new Outcome($item, $mode, Action::Update, $wrote ? 'Updated'.$note : 'Photos sent', $fields, $attributeNames, $name, written: true, photos: $urls, photosSent: $sent, attributesSkipped: $skipped, photosPresent: $present);
    }

    /**
     * Create a listing for a store code no listing has.
     *
     * @param  SyncItem  $item  The item.
     * @param  Mode  $mode  The silo's mode, dry run or live.
     * @param  string  $account  The account group the silo keeps the item's kind in.
     */
    private function create(SyncItem $item, Mode $mode, string $account): Outcome
    {
        // An empty address clears one on an existing listing; a new listing has none to clear, so none is sent
        $send = array_filter($item->fields, static fn (mixed $value, string $field): bool => $field !== 'storefrontAddress' || $value !== [], ARRAY_FILTER_USE_BOTH);

        // A service-area listing is created with its places in place of an address
        $required = array_key_exists('serviceArea', $send) ? array_diff(self::REQUIRED_FOR_CREATE, ['storefrontAddress']) : self::REQUIRED_FOR_CREATE;
        $missing = array_diff($required, array_keys($send));

        if ($missing !== []) {
            return new Outcome($item, $mode, Action::Skip, 'Cannot create, missing '.implode(', ', $missing));
        }

        $fields = array_keys($send);
        $attributeNames = array_keys($item->attributes);

        // A new listing gets every photo
        $photos = Photo::toSend($item->photos, []);
        $urls = Photo::urls($photos);

        if ($mode !== Mode::Live) {
            return new Outcome($item, $mode, Action::Create, 'Dry run, no listing created'.$this->silos->capNote($item->silo), $fields, $attributeNames, photos: $urls);
        }

        // Wait while Google's daily limit is paused or today's budget is spent
        $resumeAt = $this->quota->resumeAt();
        if ($resumeAt !== null) {
            $why = $this->quota->isPaused() ? "Creates paused by Google's daily create limit" : 'Daily create budget of '.$this->quota->budget().' spent';

            return $this->deferred($item, $mode, $why, $resumeAt, $fields, $attributeNames, $urls);
        }

        $this->quota->recordCreate();

        try {
            $created = $this->client->create($account, $send, $item->storeCode);
        } catch (RateLimitedException $rateLimitedException) {
            // A per-day refusal holds every create until the quota resets; a per-minute one is retried as usual
            if ($rateLimitedException->daily) {
                return $this->deferred($item, $mode, $rateLimitedException->getMessage(), $this->quota->pause(), $fields, $attributeNames, $urls);
            }

            return $this->failure($item, $mode, $rateLimitedException, '', $fields, $attributeNames, photos: $urls);
        } catch (ApiException $apiException) {
            return $this->failure($item, $mode, $apiException, '', $fields, $attributeNames, photos: $urls);
        }

        // Remember it, so the same store code later in the run is not created a second time
        $name = Values::str($created['name'] ?? null);
        $this->index->add($account, ['name' => $name, 'storeCode' => $item->storeCode] + $send);

        // The listing exists now; a failure setting its attributes is reported, and the next run sets them as an update
        $skipped = [];

        if ($item->attributes !== [] && $name !== '') {
            try {
                $accepted = $this->acceptedAttributes($item->attributes, $name, $skipped);

                if ($accepted !== []) {
                    $this->client->updateAttributes($name, $accepted);
                }
            } catch (ApiException $apiException) {
                return $this->failure($item, $mode, $apiException, $name, $fields, $attributeNames, written: true, photos: $urls, attributesSkipped: $skipped);
            }
        }

        // A listing Google did not name cannot be addressed, so its photos wait for the next run
        [$sent, $refused] = $name === '' ? [[], null] : $this->sendPhotos($account, $name, $photos);

        if ($refused instanceof ApiException) {
            return $this->failure($item, $mode, $refused, $name, $fields, $attributeNames, true, $urls, $sent, $skipped);
        }

        return new Outcome($item, $mode, Action::Create, 'Created', $fields, $attributeNames, $name, written: true, photos: $urls, photosSent: $sent, attributesSkipped: $skipped);
    }

    /**
     * Send photos to a listing one at a time, noting each address Google accepts.
     *
     * One refused photo does not stop the ones after it; the first refusal is the
     * one returned, named by its address. A rate limit ends the sending at once,
     * since every later photo would be refused for the same reason, and is the
     * failure returned even after a refusal, so the run is retried; a refused
     * photo is not recorded as sent, so the next run sends it again and reports
     * it then. The WordPress sync behaves the same way.
     *
     * Google takes one logo and refuses a second with a 400 that gives no reason,
     * so a listing that already holds one is not sent another: its address counts
     * as sent, or the same refusal would come back on every run.
     *
     * @param  string  $account  The account group the listing is in.
     * @param  string  $name  The listing's resource name.
     * @param  list<Photo>  $photos  The photos to send.
     * @param  bool  $mayHoldLogo  Whether the listing may already hold a logo, which only an existing listing can.
     * @return array{0: list<string>, 1: ?ApiException, 2: list<string>} The addresses Google accepted or the listing already holds, the failure to report, if any, and the logo addresses left unsent because the listing has one.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: FalseToTrue
    private function sendPhotos(string $account, string $name, array $photos, bool $mayHoldLogo = false): array
    {
        $sent = [];
        $present = [];
        $refused = null;

        // The listing's photos are read only when a logo is among those to send
        try {
            $holdsLogo = $mayHoldLogo && in_array(Photo::LOGO, array_column($photos, 'category'), true) && $this->holdsLogo($account, $name);
        } catch (RateLimitedException $rateLimitedException) {
            return [$sent, $rateLimitedException, $present];
        }

        foreach ($photos as $photo) {
            if ($holdsLogo && $photo->category === Photo::LOGO) {
                $sent[] = $photo->url;
                $present[] = $photo->url;

                continue;
            }

            try {
                $this->client->uploadPhoto($account, $name, $photo);
                $sent[] = $photo->url;
            } catch (RateLimitedException $rateLimitedException) {
                return [$sent, new RateLimitedException($photo->url.': '.$rateLimitedException->getMessage()), $present];
            } catch (ApiException $apiException) {
                $refused ??= new ApiException($photo->url.': '.$apiException->getMessage());
            }
        }

        return [$sent, $refused, $present];
    }

    /**
     * Whether a listing already holds a logo.
     *
     * Google lists an uploaded logo under `PROFILE`. A read that fails says
     * nothing, so the logo is then sent as before; a rate limit is not swallowed.
     *
     * @param  string  $account  The account group the listing is in.
     * @param  string  $name  The listing's resource name.
     *
     * @throws RateLimitedException When Google asks the caller to slow down.
     */
    private function holdsLogo(string $account, string $name): bool
    {
        try {
            return in_array('PROFILE', $this->client->mediaCategories($account, $name), true);
        } catch (RateLimitedException $rateLimitedException) {
            throw $rateLimitedException;
        } catch (ApiException) {
            return false;
        }
    }

    /**
     * The attributes Google accepts for the listing, naming the rest.
     *
     * Google rejects an attribute update that names one the listing's category
     * does not take, so one unavailable name would fail the whole request and
     * leave the others unset. The accepted list is read only when there is
     * something to write.
     *
     * @param  array<string, bool>  $attributes  The attributes to write.
     * @param  string  $name  The listing's resource name.
     * @param  list<string>  $skipped  Receives the names left out.
     * @return array<string, bool>
     *
     * @throws ApiException When the available attributes cannot be read.
     */
    private function acceptedAttributes(array $attributes, string $name, array &$skipped): array
    {
        if ($attributes === []) {
            return [];
        }

        $accepted = array_intersect_key($attributes, array_flip($this->client->availableAttributes($name)));
        $skipped = array_keys(array_diff_key($attributes, $accepted));

        return $accepted;
    }

    /**
     * The outcome of a create that waits for the daily quota: not settled, and naming when it may go.
     *
     * @param  SyncItem  $item  The item.
     * @param  Mode  $mode  The silo's mode.
     * @param  string  $why  Why it waits.
     * @param  int  $resumeAt  The Unix time it may go again.
     * @param  list<string>  $fields  The fields it would write.
     * @param  list<string>  $attributes  The attributes it would write.
     * @param  list<string>  $photos  The addresses of the photos it would send.
     */
    private function deferred(SyncItem $item, Mode $mode, string $why, int $resumeAt, array $fields, array $attributes, array $photos): Outcome
    {
        return new Outcome($item, $mode, Action::Deferred, $why.'; creates resume at '.CreateQuota::format($resumeAt), $fields, $attributes, photos: $photos, resumeAt: $resumeAt);
    }

    /**
     * The outcome of a failed call; only a rate limit is worth retrying.
     *
     * @param  SyncItem  $item  The item.
     * @param  Mode  $mode  The silo's mode.
     * @param  ApiException  $apiException  The failure.
     * @param  string  $name  The listing's resource name, when one is known.
     * @param  list<string>  $fields  The fields that were being written.
     * @param  list<string>  $attributes  The attributes that were being written.
     * @param  bool  $written  Whether a write had already gone through.
     * @param  list<string>  $photos  The addresses of the photos that were being sent.
     * @param  list<string>  $photosSent  The addresses Google accepted before the failure.
     * @param  list<string>  $attributesSkipped  The attributes the listing does not take.
     * @param  list<string>  $photosPresent  The logo addresses left unsent because the listing holds one.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: FalseToTrue
    private function failure(SyncItem $item, Mode $mode, ApiException $apiException, string $name, array $fields = [], array $attributes = [], bool $written = false, array $photos = [], array $photosSent = [], array $attributesSkipped = [], array $photosPresent = []): Outcome
    {
        return new Outcome(
            $item,
            $mode,
            Action::Error,
            $apiException->getMessage(),
            $fields,
            $attributes,
            $name,
            $apiException instanceof RateLimitedException,
            $written,
            $photos,
            $photosSent,
            attributesSkipped: $attributesSkipped,
            photosPresent: $photosPresent,
        );
    }
}
