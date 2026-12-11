<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * The business's reply to a review, as Google returns it.
 */
final readonly class ReviewReply
{
    /**
     * @param  string  $comment  The reply text.
     * @param  ?string  $updateTime  When it was last changed, RFC 3339.
     * @param  ?string  $state  `PENDING`, `REJECTED` or `APPROVED`; `reviews.get` leaves it out.
     * @param  ?string  $policyViolation  Why a rejected reply was rejected; Google may add values.
     */
    public function __construct(
        public string $comment,
        public ?string $updateTime,
        public ?string $state,
        public ?string $policyViolation,
    ) {}
}
