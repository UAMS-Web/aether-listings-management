<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Illuminate\Support\Facades\Cache;

/**
 * The order of the changes asked of one review's public reply.
 *
 * Each change takes a new number when its turn to be sent comes, and a queued retry carries the number it
 * was given. A retry whose number is no longer the latest has been replaced by a later change, so it must
 * not send: it would put old wording over a newer reply, or bring back a reply that was deleted. The
 * numbers are random, so none is given twice, not even after the cache is cleared: a cleared cache makes
 * every waiting retry stale, which sends nothing. The failure goes toward not writing.
 *
 * The number is kept by the review's location and id, which is all a deleted review is known by, so the
 * deletion can put its reason in the number's place: no retry queued before it holds the number then, and
 * a lost entry makes it stale like any other. Numbers kept under the review's whole name, as they were before
 * #188, are not read, so a retry waiting across that upgrade is stale.
 */
final class ReplyRequests
{
    /**
     * The seconds a review's counter is kept, longer than the last retry can wait.
     *
     * A cache store decides whether a key still lives at the very second it lapses, so one second more
     * cannot be told apart from the value.
     */
    // @pest-mutate-ignore: IncrementInteger
    private const int KEEP_SECONDS = 2592000;

    /**
     * Number a new change to a review's reply, replacing every earlier one. Called under the lock that
     * orders the changes to one review, as the change is about to be written to Google.
     *
     * @param  string  $review  The review's resource name.
     * @return int The number of this change.
     */
    public function begin(string $review): int
    {
        // The bounds only set how unlikely a repeat is
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $number = random_int(1, PHP_INT_MAX);

        // A change asked for after the review came back is about the review as it is now
        Cache::put(self::key($review), $number, self::KEEP_SECONDS);

        return $number;
    }

    /**
     * Note that a review was deleted here, so no retry queued before then is sent, even where the review
     * is stored again by the time it runs. The reason takes the place of the latest number, and the next
     * change asked for takes it back.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @param  string  $reason  `ReplyHistory::EXPIRED` or `ReplyHistory::REMOVED`.
     */
    public function close(string $location, string $reviewId, string $reason): void
    {
        Cache::put(self::reviewKey($location, $reviewId), $reason, self::KEEP_SECONDS);
    }

    /**
     * Why a review was deleted here since the last change to its reply was asked for, or null where it was not.
     *
     * @param  string  $review  The review's resource name.
     */
    public function closed(string $review): ?string
    {
        $reason = Cache::get(self::key($review));

        return in_array($reason, [ReplyHistory::EXPIRED, ReplyHistory::REMOVED], true) ? $reason : null;
    }

    /**
     * Whether no change has been asked for since this one.
     *
     * @param  string  $review  The review's resource name.
     * @param  int  $number  The number the change was given.
     */
    public function isCurrent(string $review, int $number): bool
    {
        // Some stores, Redis among them, give a number back as text
        $latest = Cache::get(self::key($review));

        return is_numeric($latest) && (int) $latest === $number;
    }

    /**
     * Note that Google took this change.
     *
     * @param  string  $review  The review's resource name.
     * @param  int  $number  The number of the change.
     */
    public function wrote(string $review, int $number): void
    {
        Cache::put(self::writtenKey($review), $number, self::KEEP_SECONDS);
    }

    /**
     * Whether no later change has reached Google, so what this one did is still the reply. A note that is
     * gone says nothing later did.
     *
     * @param  string  $review  The review's resource name.
     * @param  int  $number  The number of the change.
     */
    public function stands(string $review, int $number): bool
    {
        $written = Cache::get(self::writtenKey($review));

        return ! is_numeric($written) || (int) $written === $number;
    }

    /**
     * The cache key that serializes the changes to one review's reply.
     *
     * @param  string  $review  The review's resource name.
     */
    public static function lockKey(string $review): string
    {
        return 'listings-management:reply-lock:'.sha1($review);
    }

    private static function writtenKey(string $review): string
    {
        return 'listings-management:reply-written:'.sha1($review);
    }

    private static function key(string $review): string
    {
        $parts = ReviewReplies::parts($review);

        // A name that is no review is refused before it is numbered, and keeps a key of its own all the same
        return $parts === null ? 'listings-management:reply-request:'.sha1($review) : self::reviewKey($parts['location'], $parts['id']);
    }

    private static function reviewKey(string $location, string $reviewId): string
    {
        return 'listings-management:reply-request:'.sha1($location.'/reviews/'.$reviewId);
    }
}
