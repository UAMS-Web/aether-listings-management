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
     * Delete a review: every version, the reviewer fields and its state.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     */
    public function delete(string $location, string $reviewId): void;

    /**
     * Delete the versions stored longer than the retention limit allows, and the
     * state of any review with no version left. Does nothing with no limit.
     *
     * @param  DateTimeImmutable  $now  When the purge runs.
     * @return int How many versions were deleted.
     */
    public function purge(DateTimeImmutable $now): int;
}
