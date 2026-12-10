<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Reading reviews and writing replies to them. It stores nothing.
 *
 * An interface, so Google's separate Business Profile Reviews API can stand in
 * for the v4 one without a change to what calls it.
 */
interface ReviewsGateway
{
    /** The most reviews Google returns in one page. */
    public const int MAX_PAGE_SIZE = 50;

    /** The most listings one batch read takes. */
    public const int MAX_BATCH = 50;

    /**
     * One page of a listing's reviews.
     *
     * @param  string  $account  The account group, `accounts/123`.
     * @param  string  $listing  The listing, `locations/456`.
     * @param  string  $pageToken  The previous page's token; empty for the first.
     * @param  string  $orderBy  `updateTime desc`, `rating` or `rating desc`.
     */
    public function page(string $account, string $listing, string $pageToken = '', int $pageSize = self::MAX_PAGE_SIZE, string $orderBy = 'updateTime desc'): ReviewPage;

    /**
     * One page of the reviews of several listings in one account group.
     *
     * @param  string  $account  The account group, `accounts/123`.
     * @param  list<string>  $listings  One to self::MAX_BATCH listings, each `locations/456`.
     * @param  string  $pageToken  The previous page's token; empty for the first.
     * @param  string  $orderBy  `updateTime desc` or `rating desc`.
     */
    public function batch(string $account, array $listings, string $pageToken = '', int $pageSize = self::MAX_PAGE_SIZE, string $orderBy = 'updateTime desc'): ReviewPage;

    /**
     * One review by its resource name.
     */
    public function get(string $review): Review;

    /**
     * Post the reply to a review, replacing any there is.
     */
    public function updateReply(string $review, string $comment): ReviewReply;

    /**
     * Delete the reply to a review.
     */
    public function deleteReply(string $review): void;
}
