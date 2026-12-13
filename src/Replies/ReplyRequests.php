<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Illuminate\Support\Facades\Cache;

/**
 * The order of the changes asked of one review's public reply.
 *
 * Each change takes the next number when it is asked for, and a queued retry carries the number it was
 * asked with. A retry whose number is no longer the latest has been replaced by a later change, so it
 * must not send: it would put old wording over a newer reply, or bring back a reply that was deleted.
 * The counter lives in the cache, so a cache that is cleared makes every waiting retry stale, which
 * sends nothing: the failure goes toward not writing.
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
     * Number a new change to a review's reply.
     *
     * @param  string  $review  The review's resource name.
     * @return int The number of this change, greater than every earlier one.
     */
    public function begin(string $review): int
    {
        $key = self::key($review);

        Cache::add($key, 0, self::KEEP_SECONDS);

        $number = Cache::increment($key);

        // Every store that increments returns the new count; 0 only keeps the type honest and ends the retry as stale
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        return is_int($number) ? $number : 0;
    }

    /**
     * Whether no change has been asked for since this one.
     *
     * @param  string  $review  The review's resource name.
     * @param  int  $number  The number the change was given.
     */
    public function isCurrent(string $review, int $number): bool
    {
        return self::latest($review) === $number;
    }

    /**
     * Whether a later change has been asked for since this one. A counter that cannot be read says no,
     * so a change being made now is not dropped for it.
     *
     * @param  string  $review  The review's resource name.
     * @param  int  $number  The number the change was given.
     */
    public function isReplaced(string $review, int $number): bool
    {
        return self::latest($review) > $number;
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

    private static function latest(string $review): ?int
    {
        // Some stores, Redis among them, give a counter back as text
        $latest = Cache::get(self::key($review));

        return is_numeric($latest) ? (int) $latest : null;
    }

    private static function key(string $review): string
    {
        return 'listings-management:reply-request:'.sha1($review);
    }
}
