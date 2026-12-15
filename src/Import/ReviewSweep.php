<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use DateTimeImmutable;
use DateTimeZone;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyChanges;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewSweepSeenRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The daily sweep that keeps stored reviews in step with Google when notifications are missed.
 *
 * Each listing is swept in two passes, a page at a time, from where the last call stopped.
 * The recent pass reads reviews from the newest back to the time the last completed pass
 * covered, every review tied at that time included, and moves that time on only once the
 * whole interval is stored. The removal pass reads the complete list, then asks Google for
 * each stored review the list lacked, and deletes it only when Google says it is gone.
 */
final readonly class ReviewSweep
{
    /** The refusals in a row after which a listing is given up for the day. */
    public const int MOST_REFUSALS = 5;

    /**
     * @param  SyncedListings  $listings  Which listings the site syncs.
     * @param  ReviewsGateway  $reviews  Reads the reviews.
     * @param  ReviewStore  $store  Where the reviews are kept.
     * @param  ReviewMapper  $mapper  Turns a review into the version stored.
     * @param  ReplyChanges  $changes  Records a reply changed on Google's side.
     */
    public function __construct(
        private SyncedListings $listings,
        private ReviewsGateway $reviews,
        private ReviewStore $store,
        private ReviewMapper $mapper = new ReviewMapper,
        private ReplyChanges $changes = new ReplyChanges,
    ) {}

    /**
     * Start today's sweep, unless one has started today: find the listings the site syncs.
     *
     * A listing keeps the time its recent reviews are covered to from sweep to sweep. A
     * listing the site no longer syncs is dropped, but only when every account group was read.
     *
     * @return ?Plan The listings found, or null when today's sweep is already under way.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    public function start(DateTimeImmutable $now): ?Plan
    {
        $today = self::day($now);

        if (ReviewSweepRecord::query()->where('cycle', $today)->exists()) {
            return null;
        }

        $synced = $this->listings->all();

        foreach ($synced['listings'] as $listing) {
            $record = ReviewSweepRecord::query()->firstOrNew(['listing' => $listing['listing']]);
            $record->forceFill([
                'account' => $listing['account'],
                'location_entry_id' => $listing['location_entry_id'],
                'provider_entry_id' => $listing['provider_entry_id'],
                'cycle' => $today,
                'status' => ListingResult::PENDING,
                'reason' => null,
                'attempts' => 0,
                'recent_done' => false,
                'recent_token' => null,
                'recent_newest' => null,
                'recent_pages' => 0,
                'removal_done' => false,
                'removal_listed' => false,
                'removal_token' => null,
                'removal_pages' => 0,
                'recovered' => 0,
                'removed' => 0,
                'inconclusive' => 0,
            ])->save();
            ReviewSweepSeenRecord::query()->where('sweep_id', $record->getKey())->delete();
        }

        // With an account group unread, its listings are not known to be gone
        if ($synced['refused'] === []) {
            foreach (ReviewSweepRecord::query()->where('cycle', '!=', $today)->get() as $gone) {
                ReviewSweepSeenRecord::query()->where('sweep_id', $gone->getKey())->delete();
                $gone->delete();
            }
        }

        return new Plan(count($synced['listings']), $synced['unmatched'], $synced['refused']);
    }

    /**
     * Sweep up to a number of pages, carrying on where the last call stopped.
     *
     * A listing Google refuses is recorded with the reason and the next one is swept.
     *
     * @param  int  $pages  The most pages to read.
     * @param  DateTimeImmutable  $now  When they are fetched.
     * @return bool Whether any listing is still to be swept today.
     *
     * @throws RateLimitedException When Google still asks to slow down after the retries; the place is kept.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in; the place is kept.
     */
    public function read(int $pages, DateTimeImmutable $now): bool
    {
        $today = self::day($now);

        while ($pages > 0) {
            $record = $this->next($today);

            if (! $record instanceof ReviewSweepRecord) {
                return false;
            }

            $this->step($record, $now);
            $pages--;
        }

        return $this->next($today) instanceof ReviewSweepRecord;
    }

    /**
     * Every listing of the sweep, with where it stands.
     *
     * @return list<array{listing: string, status: string, covered_to: string, recovered: int, removed: int, inconclusive: int, reason: string}>
     */
    public function results(): array
    {
        $results = [];

        foreach (ReviewSweepRecord::query()->orderBy('id')->get() as $record) {
            $results[] = [
                'listing' => self::text($record, 'listing'),
                'status' => self::text($record, 'status'),
                'covered_to' => self::text($record, 'checkpoint'),
                'recovered' => self::count($record, 'recovered'),
                'removed' => self::count($record, 'removed'),
                'inconclusive' => self::count($record, 'inconclusive'),
                'reason' => self::text($record, 'reason'),
            ];
        }

        return $results;
    }

    /**
     * The UTC day a sweep belongs to.
     */
    private static function day(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }

    private static function text(ReviewSweepRecord $record, string $column): string
    {
        return Values::str($record->getAttribute($column));
    }

    private static function count(ReviewSweepRecord $record, string $column): int
    {
        return (int) Values::str($record->getAttribute($column));
    }

    /**
     * The next listing of today's sweep that is still to be swept.
     */
    private function next(string $today): ?ReviewSweepRecord
    {
        return ReviewSweepRecord::query()->where('cycle', $today)->where('status', ListingResult::PENDING)->orderBy('attempts')->orderBy('id')->first();
    }

    /**
     * Read one page of a listing, in the pass it is in.
     */
    private function step(ReviewSweepRecord $record, DateTimeImmutable $now): void
    {
        try {
            if (! $record->getAttribute('recent_done')) {
                $this->recent($record, $now);
            } elseif (! $record->getAttribute('removal_done')) {
                $this->removals($record, $now);
            }
        } catch (UnavailableException $unavailableException) {
            throw $unavailableException;
        } catch (RateLimitedException $rateLimitedException) {
            // A used-up quota is not the listing's doing, so it is not counted against it
            if (! $rateLimitedException->daily) {
                $attempts = self::count($record, 'attempts') + 1;
                $record->forceFill(['attempts' => $attempts]);

                // One listing Google keeps failing on must not be asked for without end
                if ($attempts >= self::MOST_REFUSALS) {
                    $this->fail($record, $rateLimitedException->getMessage());

                    return;
                }

                $record->save();
            }

            throw $rateLimitedException;
        } catch (ApiException $apiException) {
            $this->fail($record, $apiException->getMessage());

            return;
        }

        if ($record->getAttribute('recent_done') && $record->getAttribute('removal_done')) {
            $record->forceFill(['status' => ListingResult::DONE])->save();
        }
    }

    /**
     * One page of the recent pass: the reviews from the newest back to what the last pass covered.
     */
    private function recent(ReviewSweepRecord $record, DateTimeImmutable $now): void
    {
        $listing = self::text($record, 'listing');
        $token = self::text($record, 'recent_token');
        $checkpoint = self::text($record, 'checkpoint');
        $newest = self::text($record, 'recent_newest');
        $recovered = self::count($record, 'recovered');
        $row = $record->getAttributes();

        $page = $this->reviews->page(self::text($record, 'account'), $listing, $token);
        $covered = false;

        foreach ($page->reviews as $review) {
            $edited = $this->mapper->edited($review);

            if ($edited instanceof DateTimeImmutable) {
                $time = Timestamps::text($edited);
                $newest = max($newest, $time);

                // The newest first, so the first one older than the checkpoint ends the interval; a tie is read, and with no checkpoint
                // (an empty text sorts before every time) nothing is older
                if ($time < $checkpoint) {
                    $covered = true;

                    break;
                }
            }

            $fresh = $this->mapper->stored($review, $listing, $row);

            if ($fresh instanceof StoredReview && $this->keep($fresh, self::text($record, 'account'), $now)) {
                $recovered++;
            }
        }

        $pages = self::count($record, 'recent_pages') + 1;
        $next = $page->nextPageToken;

        // A list that ends, or goes round, has been read to the end
        if ($covered || $next === '' || $next === $token) {
            $record->forceFill([
                'checkpoint' => max($checkpoint, $newest) === '' ? null : max($checkpoint, $newest),
                'recent_done' => true,
                'recent_token' => null,
                'recent_newest' => null,
                'recent_pages' => 0,
                'recovered' => $recovered,
            ])->save();

            return;
        }

        if ($pages >= Client::MAX_PAGES) {
            $this->fail($record, 'The recent reviews did not end within '.Client::MAX_PAGES.' pages, so the covered time stays where it was');

            return;
        }

        $record->forceFill(['recent_token' => $next, 'recent_newest' => $newest === '' ? null : $newest, 'recent_pages' => $pages, 'recovered' => $recovered])->save();
    }

    /**
     * Store a version and say whether it was news: a review, an edit or a reply the store lacked.
     */
    private function keep(StoredReview $fresh, string $account, DateTimeImmutable $now): bool
    {
        $news = false;

        $this->changes->saved($this->store, $account, $fresh, function (?StoredReview $held) use ($fresh, $now, &$news): bool {
            if (! $this->store->save($fresh, $now)) {
                // The sweep reads only the news, and a save that stored nothing leaves no change to record either way
                // @pest-mutate-ignore: FalseToTrue
                return false;
            }

            $news = ! $held instanceof StoredReview || $held->version() !== $fresh->version() || $held->replyVersion() !== $fresh->replyVersion();

            return true;
        });

        return $news;
    }

    /**
     * One step of the removal pass: a page of the complete list, then the check of what it lacked.
     */
    private function removals(ReviewSweepRecord $record, DateTimeImmutable $now): void
    {
        if (! $record->getAttribute('removal_listed')) {
            $this->listed($record);

            if (! $record->getAttribute('removal_listed')) {
                return;
            }
        }

        $this->confirm($record, $now);
    }

    /**
     * Read one page of the complete list, noting every review on it.
     */
    private function listed(ReviewSweepRecord $record): void
    {
        $token = self::text($record, 'removal_token');
        $page = $this->reviews->page(self::text($record, 'account'), self::text($record, 'listing'), $token);

        foreach ($page->reviews as $review) {
            if ($review->reviewId !== '') {
                ReviewSweepSeenRecord::query()->updateOrCreate(['sweep_id' => $record->getKey(), 'review_id' => $review->reviewId]);
            }
        }

        $pages = self::count($record, 'removal_pages') + 1;
        $next = $page->nextPageToken;

        if ($next === '' || $next === $token) {
            $record->forceFill(['removal_listed' => true, 'removal_token' => null, 'removal_pages' => 0])->save();

            return;
        }

        // A list that never ends proves nothing about what is missing from it
        if ($pages >= Client::MAX_PAGES) {
            $this->fail($record, 'The list of reviews did not end within '.Client::MAX_PAGES.' pages, so no review was checked for removal');

            return;
        }

        $record->forceFill(['removal_token' => $next, 'removal_pages' => $pages])->save();
    }

    /**
     * Ask Google for each stored review the complete list lacked, and delete the ones it says are gone.
     *
     * A list missing a review is not proof: the page sequence may have shifted. Only a refusal that
     * names the review as not found deletes it. Any other refusal leaves it, counted as inconclusive.
     *
     * @throws RateLimitedException When Google asks to slow down; the reviews still to check stay.
     * @throws UnavailableException When Google cannot be reached or refuses the sign-in.
     */
    private function confirm(ReviewSweepRecord $record, DateTimeImmutable $now): void
    {
        $listing = self::text($record, 'listing');
        $account = self::text($record, 'account');
        $row = $record->getAttributes();
        $seen = ReviewSweepSeenRecord::query()->where('sweep_id', $record->getKey())->pluck('review_id')->map(static fn (mixed $id): string => Values::str($id))->all();
        $recovered = self::count($record, 'recovered');
        $removed = self::count($record, 'removed');
        $inconclusive = 0;

        foreach (array_diff($this->store->ids($listing), $seen) as $id) {
            try {
                $review = $this->reviews->get($account.'/'.$listing.'/reviews/'.$id);
            } catch (RateLimitedException|UnavailableException $passing) {
                // What was settled so far is kept, and the rest is asked again
                $record->forceFill(['recovered' => $recovered, 'removed' => $removed])->save();

                throw $passing;
            } catch (ApiException $apiException) {
                if ($apiException->status === 404) {
                    $this->store->delete($listing, $id);
                    $removed++;
                } else {
                    $inconclusive++;
                }

                continue;
            }

            // Google still has it, so the list only missed it
            $fresh = $this->mapper->stored($review, $listing, $row);

            if ($fresh instanceof StoredReview && $this->keep($fresh, $account, $now)) {
                $recovered++;
            }
        }

        $record->forceFill(['removal_done' => true, 'recovered' => $recovered, 'removed' => $removed, 'inconclusive' => $inconclusive])->save();
        ReviewSweepSeenRecord::query()->where('sweep_id', $record->getKey())->delete();
    }

    /**
     * Give a listing up for the day. Its covered time stays where it was.
     */
    private function fail(ReviewSweepRecord $record, string $reason): void
    {
        $record->forceFill(['status' => ListingResult::FAILED, 'reason' => $reason])->save();
        ReviewSweepSeenRecord::query()->where('sweep_id', $record->getKey())->delete();
    }
}
