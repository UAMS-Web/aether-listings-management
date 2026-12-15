<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * Try a reply again after Google asked to slow down, so a reply is not lost to a rate limit.
 *
 * Each run queues the next attempt itself, with the next backoff, and gives up
 * once the attempts are spent.
 *
 * A worker ends an attempt after 100 seconds, inside the 120 the reply's locks live. A send, its
 * read-back (ReviewReplies::READ_BACK_SECONDS and the page in flight at that point) and the records
 * after it end well inside that, so an attempt is not killed between Google taking the reply and
 * the add-on recording it.
 */
#[Timeout(self::TIMEOUT_SECONDS)]
final class RetryReviewReply implements ShouldQueue
{
    use Queueable;

    /** The most attempts, the first included. */
    public const int MAX_ATTEMPTS = 6;

    /** The seconds a worker lets one attempt run. */
    // Coverage records no hit on a constant's line, so no test is tied to its mutants, although the
    // test reading the timeout attribute asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const int TIMEOUT_SECONDS = 100;

    /**
     * @param  ReplyAction  $action  What to do.
     * @param  string  $review  The review's resource name.
     * @param  string  $comment  The reply text, for a post; empty for a deletion.
     * @param  int  $attempt  Which try this is.
     * @param  ?string  $by  The id of the user who asked, checked again before the retry sends.
     * @param  ?int  $request  The number the change was given when it was asked for.
     * @param  ?int  $version  The saved reply's version that was approved, where approval is on.
     */
    public function __construct(public readonly ReplyAction $action, public readonly string $review, public readonly string $comment, public readonly int $attempt, public readonly ?string $by = null, public readonly ?int $request = null, public readonly ?int $version = null) {}

    /**
     * Whether the configured connection holds a job to run later.
     *
     * A `sync` connection runs a job where it is queued, delay or not, and a `null` one drops it.
     */
    public static function canWait(): bool
    {
        $connection = config('aether-listings-management.reviews.queue.connection');
        // An empty name is the default connection too, which the queue manager sees to
        $driver = Queue::connection(is_string($connection) ? $connection : null);

        return ! $driver instanceof SyncQueue && ! $driver instanceof NullQueue;
    }

    /**
     * Queue a retry on the configured connection and queue.
     *
     * @param  int  $attempt  The try the job will make.
     * @param  int  $wait  The seconds before it runs.
     * @param  ?string  $by  The id of the user who asked.
     * @param  ?int  $request  The number the change was given when it was asked for.
     * @param  ?int  $version  The saved reply's version that was approved.
     */
    public static function again(ReplyAction $action, string $review, string $comment, int $attempt, int $wait, ?string $by = null, ?int $request = null, ?int $version = null): void
    {
        if ($attempt > self::MAX_ATTEMPTS) {
            Log::warning('A review reply was given up after '.self::MAX_ATTEMPTS.' rate-limited attempts: '.$review);
            self::cancel($action, $review, $comment, $by, $version);

            return;
        }

        $connection = config('aether-listings-management.reviews.queue.connection');
        $name = config('aether-listings-management.reviews.queue.name');

        dispatch(new self($action, $review, $comment, $attempt, $by, $request, $version)
            ->onConnection(is_string($connection) && $connection !== '' ? $connection : null)
            ->onQueue(is_string($name) && $name !== '' ? $name : null)
            ->delay(Date::now()->addSeconds($wait)));
    }

    /**
     * Send the retry, unless it is no longer the wanted change.
     *
     * Where the change was asked by a user, they are checked again against the review as it is now: a user
     * who lost access, or whose entry scope no longer covers the review, sends nothing. A retry for a review
     * that is no longer stored, or that a later change to the reply has replaced, is dropped inside
     * `ReviewReplies`, which reads both under the lock that orders the changes to one review.
     */
    public function handle(ReviewReplies $replies, ReviewPolicy $policy, ReviewStore $store): void
    {
        if (! $this->senderStillAllowed($policy, $store)) {
            Log::warning('A queued review reply '.$this->action->value.' was not sent, because the user who asked is no longer allowed to reply to it: '.$this->review);
            self::cancel($this->action, $this->review, $this->comment, $this->by, $this->approvedVersion());

            return;
        }

        $result = $this->action === ReplyAction::Post
            ? $replies->post($this->review, $this->comment, $this->attempt, false, $this->by, $this->request, $this->approvedVersion())
            : $replies->delete($this->review, $this->attempt, false, $this->by, $this->request);

        if (in_array($result->status, [ReplyStatus::Superseded, ReplyStatus::Gone], true)) {
            Log::warning($result->message.' '.$this->review);
        }

        // Only a rate-limited attempt names a wait
        if ($result->retryIn !== null) {
            self::again($this->action, $this->review, $this->comment, $this->attempt + 1, $result->retryIn, $this->by, $this->request, $this->approvedVersion());
        }
    }

    /**
     * The approved version the job carries. A job queued before it carried one is read back without the
     * property set at all, so it is not read directly.
     */
    private function approvedVersion(): ?int
    {
        $version = get_object_vars($this)['version'] ?? null;

        return is_int($version) ? $version : null;
    }

    /**
     * Record that a queued change will not be sent.
     */
    private static function cancel(ReplyAction $action, string $review, string $comment, ?string $by, ?int $version): void
    {
        $parts = ReviewReplies::parts($review);

        if ($parts !== null) {
            new ReplyHistory()->recordSent($parts['location'], $parts['id'], $action === ReplyAction::Post ? $comment : null, null, ReplyHistory::CANCELED, $by, $version);
        }
    }

    /**
     * Whether the user who asked may still reply to the review. A change nobody asked for by name is not checked.
     */
    private function senderStillAllowed(ReviewPolicy $policy, ReviewStore $store): bool
    {
        if ($this->by === null) {
            return true;
        }

        $parts = ReviewReplies::parts($this->review);
        $review = $parts === null ? null : $store->find($parts['location'], $parts['id']);

        // A review no longer stored is answered by the send, which names it
        if (! $review instanceof StoredReview) {
            return true;
        }

        // A user who is gone is nobody, whom the policy refuses
        $user = User::find($this->by);

        // With approval on, sending an approved reply does not take the permission to write one
        return $this->action === ReplyAction::Post && new ReplyApproval()->required()
            ? $policy->sendReply($user, $review)->allowed()
            : $policy->replyDirectly($user, $review)->allowed();
    }
}
