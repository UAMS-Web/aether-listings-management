<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Client;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReadBudget;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Review;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;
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
     * @param  Client  $client  Lists each account group's listings.
     * @param  ReviewsGateway  $reviews  Reads the reviews.
     * @param  ReviewListingLookup  $lookup  Says which listings the site syncs, and their entries.
     * @param  ReviewStore  $store  Where the reviews are kept.
     * @param  Silos  $silos  Names the account groups.
     * @param  ReadBudget  $budget  The pace of the listing reads; the gateway keeps its own.
     */
    public function __construct(
        private Client $client,
        private ReviewsGateway $reviews,
        private ReviewListingLookup $lookup,
        private ReviewStore $store,
        private Silos $silos,
        private ReadBudget $budget = new ReadBudget,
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
        $rows = [];
        $unmatched = 0;
        $refused = [];

        foreach ($this->accounts() as $account) {
            try {
                $listings = $this->budget->read(fn (): array => $this->client->listings($account));
            } catch (RateLimitedException|UnavailableException $passing) {
                throw $passing;
            } catch (ApiException $apiException) {
                $refused[$account] = $apiException->getMessage();
                Log::warning('The review import could not read the listings of '.$account.': '.$apiException->getMessage());

                continue;
            }

            foreach ($listings as $listing) {
                $name = Values::str(Values::arr($listing)['name'] ?? null);
                $entries = $name === '' ? null : $this->lookup->entriesFor($account.'/'.$name);

                if ($entries === null) {
                    $unmatched++;

                    continue;
                }

                $rows[$name] = [
                    'account' => $account,
                    'listing' => $name,
                    'location_entry_id' => $entries['locationEntryId'],
                    'provider_entry_id' => $entries['providerEntryId'],
                    'status' => ListingResult::PENDING,
                ];
            }
        }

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

        return new Plan(count($rows), $unmatched, $refused);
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
                return false;
            }

            $this->page($listing, $now);
            $pages--;
        }

        return $this->unfinished();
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
        $updated = $this->time($review->updateTime) ?? $this->time($review->createTime);

        if ($review->rating === null || $review->reviewId === '' || ! $updated instanceof DateTimeImmutable) {
            return self::UNUSABLE;
        }

        $provider = $row['provider_entry_id'] ?? null;

        $stored = $this->store->save(new StoredReview(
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
        ), $now);

        return $stored ? self::RETAINED : self::SKIPPED;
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
     * The account groups of every silo, each once.
     *
     * @return list<string>
     */
    private function accounts(): array
    {
        $accounts = [];

        foreach ($this->silos->silos as $silo) {
            foreach ($silo['accounts'] as $account) {
                if ($account !== '') {
                    $accounts[$account] = $account;
                }
            }
        }

        // The caller only walks the values, whatever their keys
        // @pest-mutate-ignore: UnwrapArrayValues
        return array_values($accounts);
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
