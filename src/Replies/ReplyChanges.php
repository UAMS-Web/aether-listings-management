<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The reply history's record of what happened to a reply on Google's side: a reply edited or added in
 * Google's own tools, and one Google rejected after taking it. A read of Google's reviews stores each
 * review through it, so it compares the review as stored before the read with the review as stored
 * after, and records only what the read changed.
 *
 * A row has no user and holds only the reply's text. Nothing is recorded for a review the read stored
 * for the first time. The read takes the lock the add-on's own sends take, so it never lands in the
 * middle of one; and a change the history already shows live on Google, such as a send whose read-back
 * did not store the reply, is not recorded again.
 */
final readonly class ReplyChanges
{
    /** Google's moderation state for a reply it rejected. */
    private const string REJECTED = 'REJECTED';

    /** The history steps after which the reply's text was live on Google. */
    private const array LIVE = [ReplyState::Posted->value, ReplyHistory::CHANGED, ReplyHistory::REJECTED];

    /**
     * @param  ReplyHistory  $history  Where the rows go.
     * @param  int  $lockWait  The seconds a read waits for a send to the same review to finish.
     */
    public function __construct(
        private ReplyHistory $history = new ReplyHistory,
        private int $lockWait = ReviewReplies::LOCK_WAIT_SECONDS,
    ) {}

    /**
     * Store a review read from Google, and record what the read changed in its reply.
     *
     * @param  ReviewStore  $store  Where the review is kept.
     * @param  string  $account  The account group the review was read from, `accounts/1`.
     * @param  StoredReview  $fresh  The review as read.
     * @param  Closure(?StoredReview): bool  $save  Stores it, given the review as stored before, answering false where it was not stored.
     */
    public function saved(ReviewStore $store, string $account, StoredReview $fresh, Closure $save): bool
    {
        try {
            // The lock's lifetime only matters when a process dies holding it, which no test can wait out
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            $lifetime = 120;

            /** @var bool $stored */
            $stored = Cache::lock(ReplyRequests::lockKey($account.'/'.$fresh->location.'/reviews/'.$fresh->reviewId), $lifetime)
                ->block($this->lockWait, function () use ($store, $fresh, $save): bool {
                    $held = $store->find($fresh->location, $fresh->reviewId);

                    if (! $save($held)) {
                        return false;
                    }

                    $this->noted($held, $store->find($fresh->location, $fresh->reviewId));

                    return true;
                });

            return $stored;
        } catch (LockTimeoutException) {
            // A send of the add-on's own still holds the reply, and the change this read brings is most
            // likely that send, which records its own rows. The review is stored all the same
            return $save($store->find($fresh->location, $fresh->reviewId));
        }
    }

    /**
     * Record what a read changed in a review's current reply. A row that cannot be read or written is
     * reported, not thrown: the review is stored whatever happens here.
     *
     * @param  ?StoredReview  $held  The review as stored before the read, null where it was not stored.
     * @param  ?StoredReview  $stored  The review as stored after it.
     */
    private function noted(?StoredReview $held, ?StoredReview $stored): void
    {
        // A review stored for the first time has no reply history to add to
        if (! $held instanceof StoredReview) {
            return;
        }

        // A deletion between the save and this read leaves no review, and a read cannot clear a reply
        if (! $stored instanceof StoredReview || $stored->replyComment === null) {
            return;
        }

        $changed = $stored->replyComment !== $held->replyComment;
        $rejected = $stored->replyState === self::REJECTED && ($changed || $held->replyState !== self::REJECTED);

        if (! $changed && ! $rejected) {
            return;
        }

        try {
            // Asked only once there is something to record, so a site without the table costs a read nothing more
            if (! $this->history->kept()) {
                return;
            }

            $last = $this->history->last($stored->location, $stored->reviewId);
            // The history already shows this text live on Google
            $known = $last !== null && $last['comment'] === $stored->replyComment && in_array($last['to'], self::LIVE, true);

            if ($changed && ! $known) {
                $this->history->record($stored->location, $stored->reviewId, $stored->replyComment, $held->replyComment === null ? null : ReplyState::Posted->value, ReplyHistory::CHANGED, null);
            }

            if ($rejected && (! $known || $last['to'] !== ReplyHistory::REJECTED)) {
                $this->history->record($stored->location, $stored->reviewId, $stored->replyComment, ReplyState::Posted->value, ReplyHistory::REJECTED, null);
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
