<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Closure;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The reply history's record of what happened to a reply on Google's side: a reply edited or added in
 * Google's own tools, and one Google rejected after taking it. A read of Google's reviews calls it with
 * the review as stored before the read and as stored after, so it records only what the read changed.
 *
 * A row has no user and holds only the reply's text. Nothing is recorded for a review the read stored
 * for the first time, nor for a change the history already shows, which is how the add-on's own sends,
 * recorded as they go, are not recorded again when a read sees them first.
 */
final readonly class ReplyChanges
{
    /** Google's moderation state for a reply it rejected. */
    private const string REJECTED = 'REJECTED';

    public function __construct(private ReplyHistory $history = new ReplyHistory) {}

    /**
     * Store a review read from Google, and record what the read changed in its reply.
     *
     * @param  ReviewStore  $store  Where the review is kept.
     * @param  StoredReview  $fresh  The review as read.
     * @param  Closure(): bool  $save  Stores it, answering false where it was not stored.
     */
    public function saved(ReviewStore $store, StoredReview $fresh, Closure $save): bool
    {
        $held = $store->find($fresh->location, $fresh->reviewId);

        if (! $save()) {
            return false;
        }

        $this->noted($held, $store->find($fresh->location, $fresh->reviewId));

        return true;
    }

    /**
     * Record what a read changed in a review's current reply.
     *
     * @param  ?StoredReview  $held  The review as stored before the read, null where it was not stored.
     * @param  ?StoredReview  $stored  The review as stored after it.
     */
    public function noted(?StoredReview $held, ?StoredReview $stored): void
    {
        // A review stored for the first time has no reply history to add to, and a read cannot clear a reply
        if (! $held instanceof StoredReview || ! $stored instanceof StoredReview || $stored->replyComment === null) {
            return;
        }

        $changed = $stored->replyComment !== $held->replyComment;
        $rejected = $stored->replyState === self::REJECTED && ($changed || $held->replyState !== self::REJECTED);

        if (! $changed && ! $rejected) {
            return;
        }

        // Asked only once there is something to record, so an unmigrated site costs a sweep nothing more
        if (! $this->history->kept()) {
            return;
        }

        $last = $this->history->last($stored->location, $stored->reviewId);
        // The history already holds this text, from a send of the add-on's own or an earlier read
        $known = $last !== null && $last['comment'] === $stored->replyComment;

        if ($changed && ! $known) {
            $this->history->recordSent($stored->location, $stored->reviewId, $stored->replyComment, $held->replyComment === null ? null : ReplyState::Posted->value, ReplyHistory::CHANGED, null);
        }

        if ($rejected && (! $known || $last['to'] !== ReplyHistory::REJECTED)) {
            $this->history->recordSent($stored->location, $stored->reviewId, $stored->replyComment, ReplyState::Posted->value, ReplyHistory::REJECTED, null);
        }
    }
}
