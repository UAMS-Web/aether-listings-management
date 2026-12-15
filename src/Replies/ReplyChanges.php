<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Throwable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyMissRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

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
     * The seconds after a reply's newest history row during which a read with no reply clears nothing, so
     * a send Google's list has not caught up with is not taken for a deletion. Not measured: how long
     * the list lags behind a send is unknown, so the window is set cautiously long.
     *
     * The tests read the constant, so a mutant that moves it by one moves the tests' own boundary with it and
     * cannot be told apart.
     */
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const int SEND_WINDOW_SECONDS = 3600;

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
     * @param  ?int  $run  The listing's row in the import run that read it, or null for a read that never confirms a deletion.
     */
    public function saved(ReviewStore $store, string $account, StoredReview $fresh, Closure $save, ?int $run = null): bool
    {
        try {
            // The lock's lifetime only matters when a process dies holding it, which no test can wait out
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            $lifetime = 120;

            /** @var bool $stored */
            $stored = Cache::lock(ReplyRequests::lockKey($account.'/'.$fresh->location.'/reviews/'.$fresh->reviewId), $lifetime)
                ->block($this->lockWait, function () use ($store, $fresh, $save, $run): bool {
                    $held = $store->find($fresh->location, $fresh->reviewId);

                    if (! $save($held)) {
                        return false;
                    }

                    $stored = $store->find($fresh->location, $fresh->reviewId);
                    $this->noted($held, $stored);

                    if ($run !== null) {
                        $this->missed($store, $fresh, $stored, $run);
                    }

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

    /**
     * Note a stored reply that a read of an import left out, and clear it once a read in a later run
     * leaves it out too. A read that returns the reply forgets the note. Nothing is cleared while the
     * reply's newest history row is inside the send window, and the note stays for the next run. A
     * failure here is reported and never stops the read.
     *
     * @param  StoredReview  $fresh  The review as read.
     * @param  ?StoredReview  $stored  The review as stored after the read.
     * @param  int  $run  The listing's row in this import run.
     */
    private function missed(ReviewStore $store, StoredReview $fresh, ?StoredReview $stored, int $run): void
    {
        try {
            if (! ReplyMissRecord::kept()) {
                return;
            }

            $where = ['location' => $fresh->location, 'review_id' => $fresh->reviewId];

            // Nothing left to clear: the read brought the reply, or no reply is stored
            if ($fresh->replyComment !== null || ! $stored instanceof StoredReview || $stored->replyComment === null) {
                ReplyMissRecord::query()->where($where)->delete();

                return;
            }

            $note = ReplyMissRecord::query()->where($where)->first();

            if ($note === null) {
                ReplyMissRecord::query()->create($where + ['import_id' => $run, 'missed_at' => Timestamps::column(DateTimeImmutable::createFromInterface(Date::now()))]);

                return;
            }

            // The same run reading the review again confirms nothing
            if ((int) Values::str($note->getAttribute('import_id')) === $run) {
                return;
            }

            $last = $this->history->kept() ? $this->history->last($stored->location, $stored->reviewId) : null;

            if ($last !== null && $last['at']->getTimestamp() > Date::now()->getTimestamp() - self::SEND_WINDOW_SECONDS) {
                return;
            }

            if ($this->history->kept()) {
                $this->history->record($stored->location, $stored->reviewId, $stored->replyComment, ReplyState::Posted->value, ReplyHistory::DELETED, null);
            }

            $store->deleteReply($stored->location, $stored->reviewId, DateTimeImmutable::createFromInterface(Date::now()), $stored);
            ReplyMissRecord::query()->where($where)->delete();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
