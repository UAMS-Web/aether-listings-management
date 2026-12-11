<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewStateRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;

/**
 * Reviews kept in the host's database.
 */
final class DatabaseReviewStore implements ReviewStore
{
    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(StoredReview $review, DateTimeImmutable $now): bool
    {
        return $this->locked($review->location, $review->reviewId, function (ReviewStateRecord $state) use ($review, $now): bool {
            $same = $this->rows($review->location, $review->reviewId)
                ->where(['review_updated_at' => Timestamps::column($review->updatedAt), 'review_updated_nanos' => $review->updatedNanos])
                ->first();
            $newest = $this->newest($review->location, $review->reviewId);
            $merge = ReviewMerge::of(
                $review,
                $same instanceof ReviewVersionRecord ? $this->review($same->getAttributes()) : null,
                $newest instanceof ReviewVersionRecord ? $this->review($newest->getAttributes()) : null,
                Values::str($state->getAttribute('reply_deleted_through')),
            );

            $row = $same ?? new ReviewVersionRecord;

            // The date a version was first stored never moves
            if (! $same instanceof ReviewVersionRecord) {
                $row->setAttribute('stored_at', Timestamps::column($now));
            }

            $this->write($row, $merge->row);

            // A purged version stays out while there is a limit. Looked up after the insert, so
            // a purge that ran meanwhile is seen, and the limit is read only for a purged one
            if (! $same instanceof ReviewVersionRecord && PurgedCopyRecord::query()->whereKey(CopyHash::review($review))->sharedLock()->exists() && $this->retention->days() !== null) {
                $row->delete();

                return false;
            }

            if ($merge->newest instanceof StoredReview && $newest instanceof ReviewVersionRecord) {
                $this->write($newest, $merge->newest);
            }

            if ($merge->conflict !== null) {
                $state->forceFill(['reply_conflict' => $merge->conflict])->save();
            }

            return true;
        });
    }

    public function deleteReply(string $location, string $reviewId, DateTimeImmutable $confirmedAt): void
    {
        $this->locked($location, $reviewId, function (ReviewStateRecord $state) use ($location, $reviewId, $confirmedAt): bool {
            $newest = $this->newest($location, $reviewId);
            $through = max(Timestamps::text($confirmedAt).'000', Values::str($state->getAttribute('reply_deleted_through')));

            if ($newest instanceof ReviewVersionRecord) {
                $current = $this->review($newest->getAttributes());
                $through = max($through, $current->replyVersion());
                $this->write($newest, $current->withReply(null));
            }

            $state->forceFill(['reply_deleted_through' => $through, 'reply_conflict' => false])->save();

            return true;
        });
    }

    public function conflicts(): array
    {
        $conflicts = [];

        foreach (ReviewStateRecord::query()->where('reply_conflict', true)->orderBy('id')->get() as $state) {
            $conflicts[] = ['location' => Values::str($state->getAttribute('location')), 'reviewId' => Values::str($state->getAttribute('review_id'))];
        }

        return $conflicts;
    }

    public function resolveReply(StoredReview $fresh): bool
    {
        return $this->locked($fresh->location, $fresh->reviewId, function (ReviewStateRecord $state) use ($fresh): bool {
            $newest = $this->newest($fresh->location, $fresh->reviewId);
            $current = $newest instanceof ReviewVersionRecord ? $this->review($newest->getAttributes()) : null;

            if (! $newest instanceof ReviewVersionRecord || $fresh->replyComment === null || $current?->replyVersion() !== $fresh->replyVersion()) {
                return false;
            }

            $this->write($newest, $current->withReply($fresh));
            $state->forceFill(['reply_conflict' => false])->save();

            return true;
        });
    }

    public function find(string $location, string $reviewId): ?StoredReview
    {
        $versions = $this->versions($location, $reviewId);

        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    public function versions(string $location, string $reviewId): array
    {
        $rows = $this->rows($location, $reviewId)
            ->orderBy('review_updated_at')
            ->orderBy('review_updated_nanos')
            ->get();

        $versions = [];

        foreach ($rows as $row) {
            $versions[] = $this->review($row->getAttributes());
        }

        return $versions;
    }

    public function state(string $location, string $reviewId): ReviewState
    {
        $row = ReviewStateRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->first()?->getAttributes() ?? [];
        $needsReply = $row['needs_reply'] ?? null;

        return new ReviewState(
            $this->text($row['acknowledged_by'] ?? null),
            Timestamps::read($row['acknowledged_at'] ?? null),
            $needsReply === null ? null : (bool) $needsReply,
            $this->text($row['needs_reply_set_by'] ?? null),
            Timestamps::read($row['needs_reply_set_at'] ?? null),
        );
    }

    public function saveState(string $location, string $reviewId, ReviewState $state): bool
    {
        if (! ReviewVersionRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->exists()) {
            return false;
        }

        ReviewStateRecord::query()->updateOrCreate(['location' => $location, 'review_id' => $reviewId], [
            'acknowledged_by' => $state->acknowledgedBy,
            'acknowledged_at' => Timestamps::column($state->acknowledgedAt),
            'needs_reply' => $state->needsReply,
            'needs_reply_set_by' => $state->needsReplySetBy,
            'needs_reply_set_at' => Timestamps::column($state->needsReplySetAt),
        ]);

        return true;
    }

    public function delete(string $location, string $reviewId): void
    {
        ReviewVersionRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->delete();
        ReviewStateRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->delete();
    }

    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->retention->days();

        if ($days === null) {
            return 0;
        }

        $count = 0;

        ReviewVersionRecord::query()
            ->where('stored_at', '<=', Timestamps::cutoff($now, $days))
            ->eachById(function (ReviewVersionRecord $row) use ($now, &$count): void {
                // Block the copy and delete it together, so neither happens alone
                $row->getConnection()->transaction(function () use ($row, $now): void {
                    PurgedCopyRecord::query()->insertOrIgnore([
                        'hash' => CopyHash::review($this->review($row->getAttributes())),
                        'purged_at' => Timestamps::column($now),
                    ]);
                    $row->delete();
                });
                $count++;
            });

        // A review with no version left takes its state with it
        ReviewStateRecord::query()
            ->whereNotExists(function (Builder $versions): void {
                $versions->from('listings_review_versions')
                    ->whereColumn('listings_review_versions.location', 'listings_review_states.location')
                    ->whereColumn('listings_review_versions.review_id', 'listings_review_states.review_id');
            })
            ->delete();

        return $count;
    }

    /**
     * Run a change to one review while no other change to it can run.
     *
     * @param  Closure(ReviewStateRecord): bool  $change  The change, given the review's state row.
     */
    private function locked(string $location, string $reviewId, Closure $change): bool
    {
        $connection = new ReviewStateRecord()->getConnection();
        $key = ['location' => $location, 'review_id' => $reviewId];

        // The write comes first, so a second writer waits here even where there is no row yet
        return $connection->transaction(function () use ($key, $change): bool {
            ReviewStateRecord::query()->insertOrIgnore($key);

            return $change(ReviewStateRecord::query()->where($key)->lockForUpdate()->firstOrFail());
        }, 3);
    }

    /**
     * The version rows of one review.
     *
     * @return EloquentBuilder<ReviewVersionRecord>
     */
    private function rows(string $location, string $reviewId): EloquentBuilder
    {
        return ReviewVersionRecord::query()->where(['location' => $location, 'review_id' => $reviewId]);
    }

    /**
     * The row of the newest version of a review.
     */
    private function newest(string $location, string $reviewId): ?ReviewVersionRecord
    {
        return $this->rows($location, $reviewId)->orderByDesc('review_updated_at')->orderByDesc('review_updated_nanos')->first();
    }

    /**
     * Write a review into a row, leaving the date it was first stored.
     */
    private function write(ReviewVersionRecord $row, StoredReview $review): void
    {
        $row->forceFill([
            'location' => $review->location,
            'review_id' => $review->reviewId,
            'review_updated_at' => Timestamps::column($review->updatedAt),
            'review_updated_nanos' => $review->updatedNanos,
            'rating' => $review->rating,
            'comment' => $review->comment,
            'reviewer_name' => $review->reviewerName,
            'reviewer_photo_url' => $review->reviewerPhotoUrl,
            'review_created_at' => Timestamps::column($review->createdAt),
            'reply_comment' => $review->replyComment,
            'reply_updated_at' => Timestamps::column($review->replyUpdatedAt),
            'reply_updated_nanos' => $review->replyUpdatedNanos,
            'reply_state' => $review->replyState,
            'reply_policy_violation' => $review->replyPolicyViolation,
            'location_entry_id' => $review->locationEntryId,
            'provider_entry_id' => $review->providerEntryId,
            'reviewer_anonymous' => $review->reviewerAnonymous,
        ])->save();
    }

    /**
     * A table row as a review.
     *
     * @param  array<array-key, mixed>  $row  The row's columns.
     */
    private function review(array $row): StoredReview
    {
        return new StoredReview(
            Values::str($row['location'] ?? null),
            Values::str($row['review_id'] ?? null),
            (int) Values::str($row['rating'] ?? null),
            Timestamps::parse($row['review_created_at'] ?? null),
            Timestamps::parse($row['review_updated_at'] ?? null),
            $this->text($row['comment'] ?? null),
            $this->text($row['reviewer_name'] ?? null),
            $this->text($row['reviewer_photo_url'] ?? null),
            $this->text($row['reply_comment'] ?? null),
            Timestamps::read($row['reply_updated_at'] ?? null),
            $this->text($row['reply_state'] ?? null),
            $this->text($row['reply_policy_violation'] ?? null),
            $this->text($row['location_entry_id'] ?? null),
            $this->text($row['provider_entry_id'] ?? null),
            (bool) ($row['reviewer_anonymous'] ?? null),
            (int) Values::str($row['review_updated_nanos'] ?? null),
            (int) Values::str($row['reply_updated_nanos'] ?? null),
        );
    }

    /**
     * A nullable text column.
     */
    private function text(mixed $value): ?string
    {
        return $value === null ? null : Values::str($value);
    }
}
