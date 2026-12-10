<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * One version of a review as Google returned it, with the entries it belongs to.
 */
final readonly class StoredReview
{
    /**
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @param  int  $rating  Stars, 1 to 5.
     * @param  DateTimeImmutable  $createdAt  When the review was written.
     * @param  DateTimeImmutable  $updatedAt  When its author last changed it.
     * @param  ?string  $comment  The review text, or null for a rating alone.
     * @param  ?string  $reviewerName  The reviewer's display name, or null for an anonymous review.
     * @param  ?string  $reviewerPhotoUrl  The address of the reviewer's profile photo.
     * @param  ?string  $replyComment  The reply text, or null with no reply.
     * @param  ?DateTimeImmutable  $replyUpdatedAt  When the reply last changed.
     * @param  ?string  $replyState  Google's state for the reply.
     * @param  ?string  $replyPolicyViolation  Why Google rejected the reply.
     * @param  ?string  $locationEntryId  The location entry the listing belongs to.
     * @param  ?string  $providerEntryId  The provider entry, for a provider's listing.
     * @param  bool  $reviewerAnonymous  Whether the author chose to stay anonymous.
     */
    public function __construct(
        public string $location,
        public string $reviewId,
        public int $rating,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?string $comment = null,
        public ?string $reviewerName = null,
        public ?string $reviewerPhotoUrl = null,
        public ?string $replyComment = null,
        public ?DateTimeImmutable $replyUpdatedAt = null,
        public ?string $replyState = null,
        public ?string $replyPolicyViolation = null,
        public ?string $locationEntryId = null,
        public ?string $providerEntryId = null,
        // Coverage records no hit on a parameter default's own line
        // @pest-mutate-ignore: FalseToTrue
        public bool $reviewerAnonymous = false,
    ) {}
}
