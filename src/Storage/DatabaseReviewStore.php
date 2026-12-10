<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;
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
        $row = ReviewVersionRecord::query()->firstOrNew([
            'location' => $review->location,
            'review_id' => $review->reviewId,
            'review_updated_at' => Timestamps::column($review->updatedAt),
        ]);

        $new = ! $row->exists;

        // The date a version was first stored never moves
        if ($new) {
            $row->setAttribute('stored_at', Timestamps::column($now));
        }

        return $row->getConnection()->transaction(function () use ($row, $review, $new): bool {
            $row->forceFill([
                'rating' => $review->rating,
                'comment' => $review->comment,
                'reviewer_name' => $review->reviewerName,
                'reviewer_photo_url' => $review->reviewerPhotoUrl,
                'review_created_at' => Timestamps::column($review->createdAt),
                'reply_comment' => $review->replyComment,
                'reply_updated_at' => Timestamps::column($review->replyUpdatedAt),
                'reply_state' => $review->replyState,
                'reply_policy_violation' => $review->replyPolicyViolation,
                'location_entry_id' => $review->locationEntryId,
                'provider_entry_id' => $review->providerEntryId,
                'reviewer_anonymous' => $review->reviewerAnonymous,
            ])->save();

            // A purged version stays out while there is a limit. Looked up after the insert, so
            // a purge that ran meanwhile is seen, and the limit is read only for a purged one
            if ($new && PurgedCopyRecord::query()->whereKey(CopyHash::review($review))->sharedLock()->exists() && $this->retention->days() !== null) {
                $row->delete();

                return false;
            }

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
        $rows = ReviewVersionRecord::query()
            ->where(['location' => $location, 'review_id' => $reviewId])
            ->orderBy('review_updated_at')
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
            (bool) ($row['reviewer_anonymous'] ?? false),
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
