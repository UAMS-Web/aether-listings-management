<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use DateTimeImmutable;
use Exception;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Review;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewImportSeenRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * Read every review of every synced listing into the store, a page at a time.
 *
 * Each listing keeps the token of the next page to read, moved on only after the
 * page before it is stored. A run cut short therefore reads that page again, which
 * stores nothing twice and counts nothing twice.
 */
final readonly class ReviewImport
{
    /** What became of a review the import saw. */
    private const string RETAINED = 'retained';

    private const string SKIPPED = 'skipped';

    private const string UNUSABLE = 'unusable';

    /** The refusals in a row after which a listing is given up. */
    public const int MOST_REFUSALS = 5;

    /**
     * @param  SyncedListings  $listings  Which listings the site syncs.
     * @param  ReviewsGateway  $reviews  Reads the reviews.
     * @param  ReviewStore  $store  Where the reviews are kept.
     */
    public function __construct(
        private SyncedListings $listings,
        private ReviewsGateway $reviews,
        private ReviewStore $store,
    ) {}

    /**
     * Whether a listing of the current import is still to be read.
     */
    public function unfinished(): bool
    {
        return ReviewImportRecord::query()->where('status', ListingResult::PENDING)->exists();
    }

    /**
     * Start a new import, forgetting the last one: find the listings the site syncs.
     *
     * An account group Google refuses is named in the plan and logged, and the
     * others are still planned. Nothing is replaced when Google cannot be reached,
     * refuses the sign-in or still asks to slow down, so a passing failure never
     * leaves listings out, nor when every account group is refused.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    public function plan(): Plan
    {
        $synced = $this->listings->all();
        $refused = $synced['refused'];
        $rows = array_map(static fn (array $listing): array => $listing + ['status' => ListingResult::PENDING], $synced['listings']);

        // The old import goes and the new one arrives together, unless nothing could be listed at all
        if ($rows !== [] || $refused === []) {
            ReviewImportRecord::query()->getConnection()->transaction(function () use ($rows): void {
                ReviewImportSeenRecord::query()->delete();
                ReviewImportRecord::query()->delete();

                foreach ($rows as $row) {
                    ReviewImportRecord::query()->create($row);
                }
            });
        }

        return new Plan(count($rows), $synced['unmatched'], $refused);
    }

    /**
     * Read and store up to a number of pages, carrying on where the last call stopped.
     *
     * A listing Google refuses is recorded with the reason and the next one is read.
     *
     * @param  int  $pages  The most pages to read.
     * @param  DateTimeImmutable  $now  When they are fetched.
     * @return bool Whether any listing is still to be read.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries; the place is kept.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in; the place is kept.
     */
    public function read(int $pages, DateTimeImmutable $now): bool
    {
        while ($pages > 0) {
            $listing = ReviewImportRecord::query()->where('status', ListingResult::PENDING)->orderBy('attempts')->orderBy('id')->first();

            if ($listing === null) {
                return $this->settle($pages, $now);
            }

            $this->page($listing, $now);
            $pages--;
        }

        return $this->unfinished() || $this->unsettled() !== null;
    }

    /**
     * Settle the replies seen with two moderation states, from a fresh list read,
     * carrying on where the last call stopped. One that cannot be settled stays
     * for the next import.
     *
     * @param  int  $pages  The most pages to read.
     * @param  DateTimeImmutable  $now  When they are fetched.
     * @return bool Whether any listing is still to be read again.
     *
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    public function settle(int $pages, DateTimeImmutable $now): bool
    {
        while ($pages > 0) {
            $next = $this->unsettled();

            if ($next === null) {
                return false;
            }

            $this->settlePage($next[0], $next[1], $now);
            $pages--;
        }

        return $this->unsettled() !== null;
    }

    /**
     * The first listing still to be read again for a reply in doubt, with those reviews' ids.
     *
     * @return ?array{ReviewImportRecord, array<string, string>}
     */
    private function unsettled(): ?array
    {
        $open = [];

        foreach ($this->store->conflicts() as $conflict) {
            $open[$conflict['location']][$conflict['reviewId']] = $conflict['reviewId'];
        }

        $record = ReviewImportRecord::query()->where('settled', false)->whereIn('listing', array_keys($open))->orderBy('id')->first();

        return $record === null ? null : [$record, $open[Values::str($record->getAttribute('listing'))]];
    }

    /**
     * Read one page again for the replies in doubt. The listing is done with once
     * they are all met, its list ends or Google refuses the read.
     *
     * @param  array<string, string>  $open  The ids of its reviews in doubt, each under itself.
     */
    private function settlePage(ReviewImportRecord $record, array $open, DateTimeImmutable $now): void
    {
        $row = $record->getAttributes();
        $listing = Values::str($row['listing'] ?? null);
        $token = Values::str($row['page_token'] ?? null);

        try {
            $page = $this->reviews->page(Values::str($row['account'] ?? null), $listing, $token);
        } catch (UnavailableException $unavailableException) {
            throw $unavailableException;
        } catch (ApiException) {
            // A refusal or a limit is not asked again in this import, so it cannot go on without end
            $record->forceFill(['settled' => true, 'page_token' => null])->save();

            return;
        }

        foreach ($page->reviews as $review) {
            $fresh = isset($open[$review->reviewId]) ? $this->stored($review, $listing, $row) : null;

            if (! $fresh instanceof StoredReview) {
                continue;
            }

            // Stored first, as any read is, so a newer edit or reply is not lost
            $this->store->save($fresh, $now);
            $this->store->resolveReply($fresh);

            unset($open[$review->reviewId]);
        }

        // PHP adds a numeric string and an integer the same way
        // @pest-mutate-ignore: RemoveIntegerCast
        $read = (int) Values::str($row['settle_pages'] ?? null) + 1;
        // A list that goes round, or never ends, is given up as the import gives one up
        $ended = $open === [] || $page->nextPageToken === '' || $page->nextPageToken === $token || $read >= Client::MAX_PAGES;

        $record->forceFill(['settled' => $ended, 'settle_pages' => $read, 'page_token' => $ended ? null : $page->nextPageToken])->save();
    }

    /**
     * Every listing of the current import.
     *
     * @return list<ListingResult>
     */
    public function results(): array
    {
        $results = [];

        foreach (ReviewImportRecord::query()->orderBy('id')->get() as $record) {
            $row = $record->getAttributes();
            $total = $row['total'] ?? null;
            $reason = $row['reason'] ?? null;

            $results[] = new ListingResult(
                Values::str($row['account'] ?? null),
                Values::str($row['listing'] ?? null),
                Values::str($row['status'] ?? null),
                (int) Values::str($row['seen'] ?? null),
                (int) Values::str($row['retained'] ?? null),
                (int) Values::str($row['skipped'] ?? null),
                (int) Values::str($row['unusable'] ?? null),
                $total === null ? null : (int) Values::str($total),
                $reason === null ? null : Values::str($reason),
            );
        }

        return $results;
    }

    /**
     * Read one page of a listing and move its place on.
     */
    private function page(ReviewImportRecord $record, DateTimeImmutable $now): void
    {
        $row = $record->getAttributes();
        $account = Values::str($row['account'] ?? null);
        $listing = Values::str($row['listing'] ?? null);
        // Null or empty asks for the first page
        $token = Values::str($row['page_token'] ?? null);

        try {
            $page = $this->reviews->page($account, $listing, $token);
        } catch (UnavailableException $unavailableException) {
            throw $unavailableException;
        } catch (RateLimitedException $rateLimitedException) {
            // A used-up quota is not the listing's doing, so it is not counted against it
            if (! $rateLimitedException->daily) {
                // PHP adds a numeric string and an integer the same way
                // @pest-mutate-ignore: RemoveIntegerCast
                $attempts = (int) Values::str($row['attempts'] ?? null) + 1;
                $record->forceFill(['attempts' => $attempts]);

                // One listing Google keeps failing on must not be asked for without end
                if ($attempts >= self::MOST_REFUSALS) {
                    $this->finish($record, ListingResult::FAILED, $rateLimitedException->getMessage());

                    return;
                }

                $record->save();
            }

            throw $rateLimitedException;
        } catch (ApiException $apiException) {
            // A saved token can lapse while the run is stopped, so the listing is read once more from the start
            if ($token !== '' && ! $record->getAttribute('restarted')) {
                $record->forceFill(['page_token' => null, 'restarted' => true])->save();

                return;
            }

            $this->finish($record, ListingResult::FAILED, $apiException->getMessage());

            return;
        }

        $id = $record->getKey();

        foreach ($page->reviews as $review) {
            ReviewImportSeenRecord::query()->updateOrCreate(
                ['import_id' => $id, 'review_id' => $review->reviewId !== '' ? $review->reviewId : $review->name],
                ['outcome' => $this->keep($review, $listing, $row, $now)],
            );
        }

        // PHP adds a numeric string and an integer the same way
        // @pest-mutate-ignore: RemoveIntegerCast
        $read = (int) Values::str($row['pages'] ?? null) + 1;

        $record->forceFill($this->counts($id) + [
            'page_token' => $page->nextPageToken,
            'attempts' => 0,
            'pages' => $read,
            'total' => $page->totalCount ?? $record->getAttribute('total'),
        ])->save();

        if ($page->nextPageToken === '') {
            $this->finish($record, ListingResult::DONE);
        } elseif ($page->nextPageToken === $token || $read >= Client::MAX_PAGES) {
            // A token handed back again, or a list without end, would hold up every listing after it
            $this->finish($record, ListingResult::FAILED, 'Google did not end the list of reviews');
        }
    }

    /**
     * Store one review.
     *
     * @param  array<array-key, mixed>  $row  The listing's import row.
     * @return string What became of it.
     */
    private function keep(Review $review, string $listing, array $row, DateTimeImmutable $now): string
    {
        $fetched = $this->stored($review, $listing, $row);

        if (! $fetched instanceof StoredReview) {
            return self::UNUSABLE;
        }

        return $this->store->save($fetched, $now) ? self::RETAINED : self::SKIPPED;
    }

    /**
     * A review as it is stored, or null where it lacks what a stored review needs.
     *
     * @param  array<array-key, mixed>  $row  The listing's import row.
     */
    private function stored(Review $review, string $listing, array $row): ?StoredReview
    {
        $edited = $this->time($review->updateTime) instanceof DateTimeImmutable ? $review->updateTime : $review->createTime;
        $updated = $this->time($edited);

        if ($review->rating === null || $review->reviewId === '' || ! $updated instanceof DateTimeImmutable) {
            return null;
        }

        $provider = $row['provider_entry_id'] ?? null;

        return new StoredReview(
            $listing,
            $review->reviewId,
            $review->rating,
            $this->time($review->createTime) ?? $updated,
            $updated,
            $review->comment === '' ? null : $review->comment,
            $review->reviewer->displayName,
            $review->reviewer->photoUrl,
            $review->reply?->comment,
            $this->time($review->reply?->updateTime),
            $review->reply?->state,
            $review->reply?->policyViolation,
            Values::str($row['location_entry_id'] ?? null),
            $provider === null ? null : Values::str($provider),
            $review->reviewer->anonymous,
            $this->nanos($edited),
            $this->nanos($review->reply?->updateTime),
        );
    }

    /**
     * The nanoseconds Google's text gives past the microsecond, which a time does not hold.
     */
    private function nanos(?string $text): int
    {
        return preg_match('/\.\d{6}(\d{1,3})/', (string) $text, $match) === 1 ? (int) str_pad($match[1], 3, '0') : 0;
    }

    /**
     * Close a listing. The ids it counted are dropped, and its counts stay.
     */
    private function finish(ReviewImportRecord $record, string $status, ?string $reason = null): void
    {
        $record->forceFill(['status' => $status, 'reason' => $reason, 'page_token' => null])->save();
        ReviewImportSeenRecord::query()->where('import_id', $record->getKey())->delete();
    }

    /**
     * The counts of the reviews seen for a listing.
     *
     * @return array{seen: int, retained: int, skipped: int, unusable: int}
     */
    private function counts(mixed $id): array
    {
        $count = static fn (string $outcome): int => ReviewImportSeenRecord::query()->where(['import_id' => $id, 'outcome' => $outcome])->count();

        $retained = $count(self::RETAINED);
        $skipped = $count(self::SKIPPED);
        $unusable = $count(self::UNUSABLE);

        return ['seen' => $retained + $skipped + $unusable, 'retained' => $retained, 'skipped' => $skipped, 'unusable' => $unusable];
    }

    /**
     * Google's RFC 3339 text as a time, or null when there is none or it cannot be read.
     */
    private function time(?string $text): ?DateTimeImmutable
    {
        if (! $text) {
            return null;
        }

        try {
            return new DateTimeImmutable($text);
        } catch (Exception) {
            return null;
        }
    }
}
