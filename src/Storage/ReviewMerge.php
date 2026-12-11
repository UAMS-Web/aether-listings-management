<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

/**
 * What to write when a review is observed again, whatever order the observations arrive in.
 *
 * The review and its reply are edited separately, so each keeps its own latest
 * version. The current reply is the one on the newest version of the review.
 */
final readonly class ReviewMerge
{
    /**
     * @param  StoredReview  $row  The version observed, as it is to be written.
     * @param  ?StoredReview  $newest  The newest version rewritten, where an older one was observed.
     * @param  ?bool  $conflict  Whether the reply's moderation state is in doubt now, or null for no change.
     */
    private function __construct(
        public StoredReview $row,
        public ?StoredReview $newest,
        public ?bool $conflict,
    ) {}

    /**
     * Merge an observation with what is stored.
     *
     * @param  StoredReview  $seen  The version observed.
     * @param  ?StoredReview  $same  The stored copy of that version.
     * @param  ?StoredReview  $newest  The newest stored version of the review.
     * @param  string  $deleted  The reply version up to which a deletion is confirmed, or empty.
     */
    public static function of(StoredReview $seen, ?StoredReview $same, ?StoredReview $newest, string $deleted): self
    {
        // A reply read before its deletion was confirmed does not come back
        if ($deleted !== '' && $seen->replyVersion() <= $deleted) {
            $seen = $seen->withReply(null);
        }

        [$reply, $conflict] = self::reply($newest, $seen);

        if (! $newest instanceof StoredReview || $seen->version() >= $newest->version()) {
            return new self($seen->withReply($reply), null, $conflict);
        }

        // An older version keeps the reply seen with it, as part of its history
        return new self($seen->withReply($seen->replyComment === null ? $same : $seen), $newest->withReply($reply), $conflict);
    }

    /**
     * The reply that is current after an observation, and whether its state is in doubt.
     *
     * @param  ?StoredReview  $held  The observation holding the current reply.
     * @param  StoredReview  $seen  The new observation.
     * @return array{?StoredReview, ?bool}
     */
    private static function reply(?StoredReview $held, StoredReview $seen): array
    {
        // A read without a reply says nothing about the one held: only a confirmed deletion clears it
        if ($seen->replyComment === null) {
            return [$held, null];
        }

        if (! $held instanceof StoredReview || $held->replyComment === null || $seen->replyVersion() > $held->replyVersion()) {
            return [$seen, false];
        }

        if ($seen->replyVersion() < $held->replyVersion()) {
            return [$held, null];
        }

        // The same reply: a single-review read has no state, and two lists may disagree
        if ($held->replyState === null) {
            return [$seen, null];
        }

        return [$held, $seen->replyState !== null && $seen->replyState !== $held->replyState ? true : null];
    }
}
