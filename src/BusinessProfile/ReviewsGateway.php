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
    /**
     * One page of a listing's reviews.
     *
     * @param  string  $account  The account group, `accounts/123`.
     * @param  string  $listing  The listing, `locations/456`.
     * @param  ?string  $pageToken  The previous page's token; null for the first.
     * @param  ?int  $pageSize  The reviews wanted; null for the most the API gives.
     * @param  ?string  $orderBy  `updateTime desc`, `rating` or `rating desc`; null for the first of these.
     * @param  ?int  $maxWait  The most seconds to wait for the read's pace and rate limits; null for no bound.
     */
    public function page(string $account, string $listing, ?string $pageToken = null, ?int $pageSize = null, ?string $orderBy = null, ?int $maxWait = null): ReviewPage;

    /**
     * One page of the reviews of several listings in one account group.
     *
     * @param  string  $account  The account group, `accounts/123`.
     * @param  list<string>  $listings  Listings in the account, each `locations/456`, as many as the API takes at once.
     * @param  ?string  $pageToken  The previous page's token; null for the first.
     * @param  ?int  $pageSize  The reviews wanted; null for the most the API gives.
     * @param  ?string  $orderBy  `updateTime desc` or `rating desc`; null for the first of these.
     */
    public function batch(string $account, array $listings, ?string $pageToken = null, ?int $pageSize = null, ?string $orderBy = null): ReviewPage;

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
