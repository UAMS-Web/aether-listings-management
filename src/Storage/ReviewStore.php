<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * Where reviews, their earlier versions and their workflow state are kept.
 */
interface ReviewStore
{
    /**
     * Store a review version, or update the stored copy of the same version.
     *
     * An update keeps the date the version was first stored.
     *
     * Observations may arrive in any order: the newest version stays current, and
     * the reply keeps its own latest version. A read that carries no reply, or no
     * moderation state, leaves what is known.
     *
     * @param  StoredReview  $review  The version Google returned.
     * @param  DateTimeImmutable  $now  When it was fetched.
     * @return bool False when this version was purged and may not be stored again.
     */
    public function save(StoredReview $review, DateTimeImmutable $now): bool;

    /**
     * The latest stored version of a review, or null when none is stored.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     */
    public function find(string $location, string $reviewId): ?StoredReview;

    /**
     * The ids of the reviews stored for a location.
     *
     * @param  string  $location  The location resource name.
     * @return list<string> Each id once, in order.
     */
    public function ids(string $location): array;

    /**
     * Every stored version of a review, oldest first.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @return list<StoredReview>
     */
    public function versions(string $location, string $reviewId): array;

    /**
     * The workflow state of a review; a review nobody touched has an empty one.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     */
    public function state(string $location, string $reviewId): ReviewState;

    /**
     * Record the workflow state of a stored review.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @param  ReviewState  $state  The new state.
     * @return bool False when no version of the review is stored.
     */
    public function saveState(string $location, string $reviewId, ReviewState $state): bool;

    /**
     * Delete a review: every version, the reviewer fields and its state. Called once Google says the
     * review is gone; the work on its reply closes as removed (see `Replies\ReplyCloseout`).
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     */
    public function delete(string $location, string $reviewId): void;

    /**
     * Clear a reply once Google confirms it is deleted, from every version. A reply
     * no newer than the one deleted is not stored again, and a newer one is kept.
     * Where the deleted reply is not given, the time of the confirmation stands
     * for it, which reads wrong by as much as this clock differs from Google's.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @param  DateTimeImmutable  $confirmedAt  When the deletion was confirmed.
     * @param  ?StoredReview  $deleted  The review as read with the reply that was deleted, where the
     *                                  caller has it. Pass it wherever it is known.
     */
    public function deleteReply(string $location, string $reviewId, DateTimeImmutable $confirmedAt, ?StoredReview $deleted = null): void;

    /**
     * The reviews whose reply was seen with two moderation states.
     *
     * @return list<array{location: string, reviewId: string}>
     */
    public function conflicts(): array;

    /**
     * Take the moderation state of a fresh list read, if it is of the reply still
     * current. A read with no reply leaves the reply and drops the doubt.
     *
     * @param  StoredReview  $fresh  The review as just listed.
     * @return bool False when the current reply is another version than the one read.
     */
    public function resolveReply(StoredReview $fresh): bool;

    /**
     * Delete the versions stored longer than the retention limit allows, and the
     * state of any review with no version left. Does nothing with no limit. The
     * work on the reply of a review with no version left closes as expired (see
     * `Replies\ReplyCloseout`).
     *
     * @param  DateTimeImmutable  $now  When the purge runs.
     * @return int How many versions were deleted.
     */
    public function purge(DateTimeImmutable $now): int;
}
