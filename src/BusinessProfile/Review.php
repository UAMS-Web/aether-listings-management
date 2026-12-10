<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * One review, as Google returns it. Times are the RFC 3339 text Google sends.
 */
final readonly class Review
{
    /**
     * @param  string  $name  The review's resource name, `accounts/1/locations/2/reviews/3`.
     * @param  string  $reviewId  The review's ID.
     * @param  string  $location  The resource name of the listing reviewed.
     * @param  Reviewer  $reviewer  Who wrote it.
     * @param  ?int  $rating  The stars, 1 to 5, or null when Google names none.
     * @param  string  $comment  The text; empty for a rating alone.
     * @param  ?string  $createTime  When it was written.
     * @param  ?string  $updateTime  When its author last changed it.
     * @param  ?ReviewReply  $reply  The business's reply, or null for none.
     */
    public function __construct(
        public string $name,
        public string $reviewId,
        public string $location,
        public Reviewer $reviewer,
        public ?int $rating,
        public string $comment,
        public ?string $createTime,
        public ?string $updateTime,
        public ?ReviewReply $reply,
    ) {}
}
