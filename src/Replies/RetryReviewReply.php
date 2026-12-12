<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * Try a reply again after Google asked to slow down, so a reply is not lost to a rate limit.
 *
 * Each run queues the next attempt itself, with the next backoff, and gives up
 * once the attempts are spent.
 */
final class RetryReviewReply implements ShouldQueue
{
    use Queueable;

    /** The most attempts, the first included. */
    public const int MAX_ATTEMPTS = 6;

    /**
     * @param  ReplyAction  $action  What to do.
     * @param  string  $review  The review's resource name.
     * @param  string  $comment  The reply text, for a post; empty for a deletion.
     * @param  int  $attempt  Which try this is.
     */
    public function __construct(
        public readonly ReplyAction $action,
        public readonly string $review,
        public readonly string $comment,
        public readonly int $attempt,
    ) {}

    /**
     * Queue a retry on the configured connection and queue.
     *
     * @param  int  $attempt  The try the job will make.
     * @param  int  $wait  The seconds before it runs.
     */
    public static function again(ReplyAction $action, string $review, string $comment, int $attempt, int $wait): void
    {
        if ($attempt > self::MAX_ATTEMPTS) {
            Log::warning('A review reply was given up after '.self::MAX_ATTEMPTS.' rate-limited attempts: '.$review);

            return;
        }

        $connection = config('aether-listings-management.reviews.queue.connection');
        $name = config('aether-listings-management.reviews.queue.name');

        dispatch(new self($action, $review, $comment, $attempt)
            ->onConnection(is_string($connection) && $connection !== '' ? $connection : null)
            ->onQueue(is_string($name) && $name !== '' ? $name : null)
            ->delay(Date::now()->addSeconds($wait)));
    }

    public function handle(ReviewReplies $replies): void
    {
        $result = $this->action === ReplyAction::Post
            ? $replies->post($this->review, $this->comment, $this->attempt, false)
            : $replies->delete($this->review, $this->attempt, false);

        // Only a rate-limited attempt names a wait
        if ($result->retryIn !== null) {
            self::again($this->action, $this->review, $this->comment, $this->attempt + 1, $result->retryIn);
        }
    }
}
