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
     * @param  bool  $carried  Whether the row takes a reply this observation did not bring, from the newest version.
     * @param  bool  $brought  Whether the observation itself carried a reply, so the row's copy is read again.
     * @param  bool  $replaced  Whether the rewritten newest version takes another reply from the observation.
     */
    private function __construct(
        public StoredReview $row,
        public ?StoredReview $newest,
        public ?bool $conflict,
        public bool $carried,
        public bool $brought,
        public bool $replaced,
    ) {}

    /**
     * Which stored version is the one observed, or null when it is a new one.
     *
     * @param  list<StoredReview>  $versions  The stored versions.
     * @param  StoredReview  $seen  The version observed.
     */
    public static function same(array $versions, StoredReview $seen): ?int
    {
        $found = null;

        foreach ($versions as $index => $version) {
            if ($version->compareVersion($seen) !== 0) {
                continue;
            }

            if ($version->updatedNanos === $seen->updatedNanos) {
                return $index;
            }

            $found = $index;
        }

        return $found;
    }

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

        // A reply kept from storage, rather than brought again, keeps its age
        $carried = $newest instanceof StoredReview && $reply === $newest
            && ($seen->replyComment === null || $seen->compareReply($newest) !== 0);

        if (! $newest instanceof StoredReview || $seen->compareVersion($newest) >= 0) {
            return new self($seen->withReply($reply), null, $conflict, $carried, $seen->replyComment !== null, false);
        }

        // An older version keeps the reply seen with it, as part of its history
        // The same reply read again does not renew the copy the newest version holds
        $replaced = $reply === $seen && ($newest->replyComment === null || $seen->compareReply($newest) !== 0);

        return new self($seen->withReply($seen->replyComment === null ? $same : $seen), $newest->withReply($reply), $conflict, false, $seen->replyComment !== null, $replaced);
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

        if (! $held instanceof StoredReview || $held->replyComment === null) {
            return [$seen, false];
        }

        $order = $seen->compareReply($held);

        if ($order > 0) {
            return [$seen, false];
        }

        if ($order < 0) {
            return [$held, null];
        }

        // The same reply: a single-review read has no state, and two lists may disagree
        if ($held->replyState === null || ($held->replyState === $seen->replyState && $held->replyPolicyViolation === null)) {
            return [$seen, null];
        }

        return [$held, $seen->replyState !== null && $seen->replyState !== $held->replyState ? true : null];
    }
}
