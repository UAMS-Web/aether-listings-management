<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyCloseout;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\PurgedCopyRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyDraftRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewStateRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;

/**
 * Reviews kept in the host's database.
 */
final class DatabaseReviewStore implements ReviewStore
{
    /** How many times a change is tried where the database reports a deadlock. */
    private const int ATTEMPTS = 3;

    /**
     * @param  RetentionPolicy  $retention  How long a copy is kept.
     * @param  ReplyCloseout  $closeout  Closes the reply work of a review as its last version is deleted.
     */
    public function __construct(private readonly RetentionPolicy $retention, private readonly ReplyCloseout $closeout = new ReplyCloseout) {}

    public function save(StoredReview $review, DateTimeImmutable $now): bool
    {
        return $this->locked($review->location, $review->reviewId, function (ReviewStateRecord $state) use ($review, $now): bool {
            $rows = [];
            $versions = [];

            foreach ($this->rows($review->location, $review->reviewId)->orderBy('review_updated_at')->orderBy('review_updated_nanos')->get() as $stored) {
                $rows[] = $stored;
                $versions[] = $this->review($stored->getAttributes());
            }

            $index = ReviewMerge::same($versions, $review);
            // Read only where the merge says a version is stored
            $newest = $rows === [] ? new ReviewVersionRecord : $rows[count($rows) - 1];
            $merge = ReviewMerge::of(
                $review,
                $index === null ? null : $versions[$index],
                $versions === [] ? null : $versions[count($versions) - 1],
                Values::str($state->getAttribute('reply_deleted_through')),
            );

            $row = $index === null ? new ReviewVersionRecord : $rows[$index];

            // The date a version was first stored never moves
            if ($index === null) {
                $row->setAttribute('stored_at', Timestamps::column($now));
            }

            // A reply neither carried here nor read again keeps its age
            if ($merge->carried) {
                $row->setAttribute('reply_stored_at', $newest->getAttribute('reply_stored_at') ?? $newest->getAttribute('stored_at'));
            } elseif ($merge->brought) {
                $row->setAttribute('reply_stored_at', null);
            }

            $this->write($row, $merge->row);

            // A purged version stays out while there is a limit. Looked up after the insert, so
            // a purge that ran meanwhile is seen, and the limit is read only for a purged one
            if ($index === null && PurgedCopyRecord::query()->whereKey(CopyHash::review($review))->sharedLock()->exists() && $this->retention->days() !== null) {
                $row->delete();

                return false;
            }

            if ($merge->newest instanceof StoredReview) {
                if ($merge->replaced) {
                    $newest->setAttribute('reply_stored_at', null);
                }

                $this->write($newest, $merge->newest);
            }

            if ($merge->conflict !== null) {
                $state->forceFill(['reply_conflict' => $merge->conflict])->save();
            }

            return true;
        });
    }

    public function deleteReply(string $location, string $reviewId, DateTimeImmutable $confirmedAt, ?StoredReview $deleted = null): void
    {
        $this->locked($location, $reviewId, function (ReviewStateRecord $state) use ($location, $reviewId, $confirmedAt, $deleted): void {
            // The reply deleted bounds it where it is known; otherwise the time of the confirmation does
            $known = $deleted?->replyVersionCeiling() ?? '';
            $through = max($known === '' ? Timestamps::text($confirmedAt).'000' : $known, Values::str($state->getAttribute('reply_deleted_through')));

            // Earlier versions lose it too, or one would bring it back once the newest is purged
            foreach ($this->rows($location, $reviewId)->get() as $row) {
                $review = $this->review($row->getAttributes());

                if ($review->replyVersion() <= $through) {
                    $this->write($row, $review->withReply(null));
                }
            }

            $newest = $this->newest($location, $reviewId);

            if ($newest instanceof ReviewVersionRecord && $this->review($newest->getAttributes())->replyComment === null) {
                $state->setAttribute('reply_conflict', false);
            }

            $state->setAttribute('reply_deleted_through', $through);
            // The deletion is remembered from when it was confirmed, whatever the reply's age
            $state->setAttribute('reply_deleted_at', max(Timestamps::text($confirmedAt), Values::str($state->getAttribute('reply_deleted_at'))));
            $state->save();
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

            if (! $newest instanceof ReviewVersionRecord) {
                return false;
            }

            $current = $this->review($newest->getAttributes());

            if ($fresh->replyComment !== null) {
                if ($current->compareReply($fresh) !== 0) {
                    return false;
                }

                $this->write($newest, $current->withReply($fresh));
            }

            $state->forceFill(['reply_conflict' => false])->save();

            return true;
        });
    }

    public function find(string $location, string $reviewId): ?StoredReview
    {
        $versions = $this->versions($location, $reviewId);

        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    public function ids(string $location): array
    {
        $ids = [];

        foreach (ReviewVersionRecord::query()->where('location', $location)->distinct()->orderBy('review_id')->pluck('review_id') as $id) {
            $ids[] = Values::str($id);
        }

        return $ids;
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
        $where = ['location' => $location, 'review_id' => $reviewId];

        $this->locked($location, $reviewId, function () use ($where, $location, $reviewId): void {
            // Only Google's word that the review is gone deletes it, so its reply work closes as removed
            if ($this->rows($location, $reviewId)->exists()) {
                $this->closeout->close($location, $reviewId, ReplyHistory::REMOVED);
            }

            $this->rows($location, $reviewId)->delete();
            ReviewStateRecord::query()->where($where)->delete();

            if (ReplyDraftRecord::kept()) {
                ReplyDraftRecord::query()->where($where)->delete();
            }

            if (ReviewAssignmentRecord::kept()) {
                ReviewAssignmentRecord::query()->where($where)->delete();
            }
        });
    }

    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->retention->days();

        if ($days === null) {
            return 0;
        }

        $count = 0;
        $cutoff = Timestamps::cutoff($now, $days);

        ReviewVersionRecord::query()
            ->where('stored_at', '<=', $cutoff)
            ->eachById(function (ReviewVersionRecord $row) use ($now, $cutoff, &$count): void {
                $location = Values::str($row->getAttribute('location'));
                $reviewId = Values::str($row->getAttribute('review_id'));

                // Every expired version of the review at once, while a save of it waits
                $count += $this->locked($location, $reviewId, function () use ($location, $reviewId, $now, $cutoff): int {
                    $expired = $this->rows($location, $reviewId)->where('stored_at', '<=', $cutoff)->get();

                    // The review's reply work goes with its last version, closed while its newest still names its entries
                    if ($expired->isNotEmpty() && ! $this->rows($location, $reviewId)->where('stored_at', '>', $cutoff)->exists()) {
                        $this->closeout->close($location, $reviewId, ReplyHistory::EXPIRED);
                    }

                    // Block each copy and delete it together, so neither happens alone
                    foreach ($expired as $version) {
                        PurgedCopyRecord::query()->insertOrIgnore([
                            'hash' => CopyHash::review($this->review($version->getAttributes())),
                            'purged_at' => Timestamps::column($now),
                        ]);
                        $version->delete();
                    }

                    return $expired->count();
                });
            });

        // Tried again on a deadlock with a save running meanwhile
        new ReviewStateRecord()->getConnection()->transaction(function () use ($cutoff): void {
            // A reply kept from an earlier copy goes when that copy would have
            ReviewVersionRecord::query()
                ->where('reply_stored_at', '<=', $cutoff)
                ->update(['reply_comment' => null, 'reply_updated_at' => null, 'reply_updated_nanos' => null, 'reply_state' => null, 'reply_policy_violation' => null, 'reply_stored_at' => null]);

            // A review with no version left takes its state with it. A confirmed reply
            // deletion is kept for the limit's length, so a late read cannot bring it back
            $this->orphans()
                ->where('reply_deleted_at', '>', $cutoff)
                ->update(['acknowledged_by' => null, 'acknowledged_at' => null, 'needs_reply' => null, 'needs_reply_set_by' => null, 'needs_reply_set_at' => null, 'reply_conflict' => false]);
            $this->orphans()
                ->where(function (EloquentBuilder $state) use ($cutoff): void {
                    $state->whereNull('reply_deleted_at')->orWhere('reply_deleted_at', '<=', $cutoff);
                })
                ->delete();
        }, self::ATTEMPTS);

        // An unsent reply is about a review, so it goes when the last version of the review does
        if (ReplyDraftRecord::kept()) {
            ReplyDraftRecord::query()
                ->whereNotExists(function (Builder $versions): void {
                    $versions->from('listings_review_versions')
                        ->whereColumn('listings_review_versions.location', 'listings_reply_drafts.location')
                        ->whereColumn('listings_review_versions.review_id', 'listings_reply_drafts.review_id');
                })
                ->delete();
        }

        // An assignment names people for a review, so it goes with the review too
        if (ReviewAssignmentRecord::kept()) {
            ReviewAssignmentRecord::query()
                ->whereNotExists(function (Builder $versions): void {
                    $versions->from('listings_review_versions')
                        ->whereColumn('listings_review_versions.location', 'listings_review_assignments.location')
                        ->whereColumn('listings_review_versions.review_id', 'listings_review_assignments.review_id');
                })
                ->delete();
        }

        return $count;
    }

    /**
     * The state rows of reviews with no version stored.
     *
     * @return EloquentBuilder<ReviewStateRecord>
     */
    private function orphans(): EloquentBuilder
    {
        return ReviewStateRecord::query()
            ->whereNotExists(function (Builder $versions): void {
                $versions->from('listings_review_versions')
                    ->whereColumn('listings_review_versions.location', 'listings_review_states.location')
                    ->whereColumn('listings_review_versions.review_id', 'listings_review_states.review_id');
            });
    }

    /**
     * Run a change to one review while no other change to it can run.
     *
     * @template TResult
     *
     * @param  Closure(ReviewStateRecord): TResult  $change  The change, given the review's state row.
     * @return TResult
     */
    private function locked(string $location, string $reviewId, Closure $change): mixed
    {
        $connection = new ReviewStateRecord()->getConnection();
        $key = ['location' => $location, 'review_id' => $reviewId];

        // The write comes first, so a second writer waits here even where there is no row yet
        return $connection->transaction(function () use ($key, $change): mixed {
            // An upsert takes the write lock at once; an ignored insert only shares it, and two writers then deadlock
            ReviewStateRecord::query()->upsert([$key], ['location', 'review_id'], ['location']);

            return $change(ReviewStateRecord::query()->where($key)->lockForUpdate()->firstOrFail());
        }, self::ATTEMPTS);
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
            $this->number($row['review_updated_nanos'] ?? null),
            $this->number($row['reply_updated_nanos'] ?? null),
        );
    }

    /**
     * A nullable number column.
     */
    private function number(mixed $value): ?int
    {
        return $value === null ? null : (int) Values::str($value);
    }

    /**
     * A nullable text column.
     */
    private function text(mixed $value): ?string
    {
        return $value === null ? null : Values::str($value);
    }
}
