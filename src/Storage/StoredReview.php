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
     * @param  ?int  $updatedNanos  Nanoseconds of `$updatedAt` past its microsecond, 0 to 999, or null where not known.
     * @param  ?int  $replyUpdatedNanos  The same for `$replyUpdatedAt`.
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
        public ?int $updatedNanos = null,
        public ?int $replyUpdatedNanos = null,
    ) {}

    /**
     * Where this version of the review falls in order, to the nanosecond.
     */
    public function version(): string
    {
        return Timestamps::text($this->updatedAt).sprintf('%03d', $this->updatedNanos ?? 0);
    }

    /**
     * Where the reply's version falls in order, or empty with no time for it.
     */
    public function replyVersion(): string
    {
        return $this->replyUpdatedAt instanceof DateTimeImmutable ? Timestamps::text($this->replyUpdatedAt).sprintf('%03d', $this->replyUpdatedNanos ?? 0) : '';
    }

    /**
     * The latest version the reply could be. A copy kept without nanoseconds
     * stands for its whole microsecond, and a deletion has to cover all of it.
     */
    public function replyVersionCeiling(): string
    {
        return $this->replyUpdatedAt instanceof DateTimeImmutable ? Timestamps::text($this->replyUpdatedAt).sprintf('%03d', $this->replyUpdatedNanos ?? 999) : '';
    }

    /**
     * How the edit time of this version compares with another's. Where either
     * was stored without nanoseconds, the two are compared to the microsecond.
     *
     * @param  StoredReview  $other  The other observation.
     */
    public function compareVersion(self $other): int
    {
        return $this->compare($this->updatedAt, $this->updatedNanos, $other->updatedAt, $other->updatedNanos);
    }

    /**
     * The same for the reply's edit time.
     *
     * @param  StoredReview  $other  The other observation.
     */
    public function compareReply(self $other): int
    {
        return $this->compare($this->replyUpdatedAt, $this->replyUpdatedNanos, $other->replyUpdatedAt, $other->replyUpdatedNanos);
    }

    /**
     * Compare two times, each with its nanoseconds where known.
     */
    private function compare(?DateTimeImmutable $time, ?int $nanos, ?DateTimeImmutable $other, ?int $otherNanos): int
    {
        $order = Timestamps::column($time) <=> Timestamps::column($other);

        return $order !== 0 || $nanos === null || $otherNanos === null ? $order : $nanos <=> $otherNanos;
    }

    /**
     * This review with the reply of another observation, or with none.
     *
     * @param  ?StoredReview  $from  The observation holding the reply.
     */
    public function withReply(?StoredReview $from): self
    {
        return new self(
            $this->location,
            $this->reviewId,
            $this->rating,
            $this->createdAt,
            $this->updatedAt,
            $this->comment,
            $this->reviewerName,
            $this->reviewerPhotoUrl,
            $from?->replyComment,
            $from?->replyUpdatedAt,
            $from?->replyState,
            $from?->replyPolicyViolation,
            $this->locationEntryId,
            $this->providerEntryId,
            $this->reviewerAnonymous,
            $this->updatedNanos,
            $from?->replyUpdatedNanos,
        );
    }
}
