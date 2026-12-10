<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * One page of reviews. Ask again with the token for the next page.
 */
final readonly class ReviewPage
{
    /**
     * @param  list<Review>  $reviews  The reviews on this page.
     * @param  string  $nextPageToken  The token for the next page; empty on the last.
     * @param  ?int  $totalCount  The listing's review count, where Google gives one.
     * @param  ?float  $averageRating  The listing's average rating, where Google gives one.
     */
    public function __construct(
        public array $reviews,
        public string $nextPageToken,
        public ?int $totalCount = null,
        public ?float $averageRating = null,
    ) {}
}
