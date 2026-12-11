<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * What people have recorded about a review. It is the add-on's own data, not Google's.
 */
final readonly class ReviewState
{
    /**
     * @param  ?string  $acknowledgedBy  The user who last looked at the review.
     * @param  ?DateTimeImmutable  $acknowledgedAt  When they did.
     * @param  ?bool  $needsReply  Set by a person, or null to derive it from the reply.
     * @param  ?string  $needsReplySetBy  The user who set it.
     * @param  ?DateTimeImmutable  $needsReplySetAt  When they did.
     */
    public function __construct(
        public ?string $acknowledgedBy = null,
        public ?DateTimeImmutable $acknowledgedAt = null,
        public ?bool $needsReply = null,
        public ?string $needsReplySetBy = null,
        public ?DateTimeImmutable $needsReplySetAt = null,
    ) {}

    /**
     * Record that a person looked at the review; the needs-reply flag is unchanged.
     *
     * @param  string  $by  The user.
     * @param  DateTimeImmutable  $at  When.
     */
    public function acknowledge(string $by, DateTimeImmutable $at): self
    {
        return new self($by, $at, $this->needsReply, $this->needsReplySetBy, $this->needsReplySetAt);
    }

    /**
     * Record that a person set or cleared the needs-reply flag, which also acknowledges.
     *
     * @param  bool  $needsReply  False records that no reply is needed.
     * @param  string  $by  The user.
     * @param  DateTimeImmutable  $at  When.
     */
    public function flag(bool $needsReply, string $by, DateTimeImmutable $at): self
    {
        return new self($by, $at, $needsReply, $by, $at);
    }

    /**
     * Whether the review still wants a reply: what a person set, else whether it has none.
     *
     * @param  StoredReview  $review  The review's latest version.
     */
    public function awaitsReply(StoredReview $review): bool
    {
        return $this->needsReply ?? $review->replyComment === null;
    }
}
