<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Closure;
use DateTimeImmutable;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ApiException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewReply;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewsGateway;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\UnavailableException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\WriteGate;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * Post, replace and delete the public reply to a review, and keep the stored review in step.
 *
 * Every refusal comes back as a result a person can read, never as an exception. A
 * reply Google took is read back from the review list, because `reviews.get` leaves
 * out the reply's moderation state.
 */
final readonly class ReviewReplies
{
    /** The most bytes Google takes in a reply (`ReviewReply.comment`). */
    public const int MAX_BYTES = 4096;

    /** The seconds before each queued retry of a rate-limited attempt. */
    public const array BACKOFF_SECONDS = [60, 120, 300, 600, 900];

    /** The seconds before the retry of an attempt refused for a per-day quota. */
    public const int DAILY_BACKOFF_SECONDS = 3600;

    /**
     * The seconds a change waits for another change to the same review's reply to finish.
     *
     * Only a wait that ends the attempt differs between values, and that takes a real wait of that length.
     */
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const int LOCK_WAIT_SECONDS = 15;

    /** The reviews read per page when the reply is read back. */
    private const int READ_BACK_PAGE_SIZE = 40;

    /** The pages of a listing's reviews read before the reply is taken from Google's own answer. */
    private const int READ_BACK_PAGES = 3;

    /**
     * The seconds one read of the read-back may spend waiting on the pace and on rate limits, short of ReadBudget's
     * first two pauses together (5 and 15), so a rate-limited read gives way to Google's answer to the write.
     *
     * Every value from 5 to 14 allows the first pause and refuses the second, so none of them can be told apart.
     */
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public const int READ_BACK_MAX_WAIT = 10;

    /**
     * The seconds after which the read-back starts no further page.
     *
     * With a send's request and the page in flight at the deadline, each up to the client's 20-second timeout, and the
     * longest wait above, a send and its read-back end inside RetryReviewReply::$timeout, which is inside the locks'
     * 120 seconds.
     */
    public const int READ_BACK_SECONDS = 30;

    /**
     * @param  ReviewsGateway  $reviews  Sends the reply and reads it back.
     * @param  ReviewStore  $store  The stored reviews.
     * @param  WriteGate  $gate  Says whether the account may be written to from this host, asked before every send.
     * @param  ReplyRequests  $requests  Orders the changes asked of one review's reply.
     * @param  int  $lockWait  The seconds a change waits for another change to the same review's reply to finish.
     * @param  ReplyApproval  $approval  Says whether a reply needs approval, asked before every send.
     */
    public function __construct(
        private ReviewsGateway $reviews,
        private ReviewStore $store,
        private WriteGate $gate,
        private ReplyRequests $requests = new ReplyRequests,
        private int $lockWait = self::LOCK_WAIT_SECONDS,
        private ReplyApproval $approval = new ReplyApproval,
        private ReplyHistory $history = new ReplyHistory,
    ) {}

    /**
     * Post a reply to a review, replacing any there is.
     *
     * @param  string  $review  The review's resource name, `accounts/1/locations/2/reviews/3`.
     * @param  string  $comment  The reply text.
     * @param  int  $attempt  Which try this is.
     * @param  bool  $queue  Whether a rate-limited attempt is queued again here; a queued retry passes false and queues itself.
     * @param  ?string  $by  The user who asked, carried to a queued retry so it can check them again.
     * @param  ?int  $request  The number a queued retry was asked with; null for a new change, which is numbered here.
     * @param  ?int  $version  The saved reply's version that was approved; with approval on and none named, the one held now.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: TrueToFalse
    public function post(string $review, string $comment, int $attempt = 1, bool $queue = true, ?string $by = null, ?int $request = null, ?int $version = null): ReplyResult
    {
        $parts = self::parts($review);

        if ($parts === null) {
            return self::invalid(ReplyAction::Post, 'The review "'.$review.'" is not a Google review name like accounts/1/locations/2/reviews/3.');
        }

        // Nothing is sent for a reply Google would refuse for its length or for having no text
        if (trim($comment) === '') {
            return self::invalid(ReplyAction::Post, 'The reply has no text.');
        }

        if (strlen($comment) > self::MAX_BYTES) {
            return self::invalid(ReplyAction::Post, sprintf('The reply is %d bytes, over the %d-byte limit Google sets.', strlen($comment), self::MAX_BYTES));
        }

        $unfilled = ReplyTemplates::unfilled($comment);

        if ($unfilled !== null) {
            return self::invalid(ReplyAction::Post, $unfilled);
        }

        // Which saved reply this send is about, settled as it is asked for and carried to every retry
        if ($version === null && $this->approval->required()) {
            $draft = $this->approval->find($parts['location'], $parts['id']);
            $version = $draft instanceof ReplyDraft && $draft->comment === $comment ? $draft->version : null;
        }

        $result = $this->ordered(ReplyAction::Post, $parts, $review, $request, $attempt, function () use ($parts, $review, $comment, $attempt, $queue, $by, $request, $version): ReplyResult {
            $blocked = $this->blocked(ReplyAction::Post, $parts['account'], $review);

            if ($blocked instanceof ReplyResult) {
                return $blocked;
            }

            // Asked here, so a queued retry and a caller with no page in front of it are held to it too
            $approved = $this->approval->required();
            $send = function () use ($parts, $review, $comment, $attempt, $queue, $by, $request, $approved, $version): ReplyResult {
                if ($approved) {
                    $why = $this->approval->unapproved($this->store->find($parts['location'], $parts['id']), $comment, $version);

                    if ($why !== null) {
                        Log::warning('A reply post for '.$review.' was not sent: '.$why);

                        return new ReplyResult(ReplyAction::Post, ReplyStatus::Blocked, $why);
                    }
                }

                $number = $request ?? $this->requests->begin($review);

                try {
                    $sent = $this->reviews->updateReply($review, $comment);
                } catch (ApiException $apiException) {
                    return $this->failed(ReplyAction::Post, $apiException, $parts, $review, $comment, $attempt, $queue, $by, $number, $version);
                }

                $this->requests->wrote($review, $number);

                // Recorded before the read-back, which can be slow: Google has the reply whatever happens next
                $this->history->recordSent($parts['location'], $parts['id'], $comment, $approved ? ReplyState::Approved->value : $this->replaced($parts), ReplyState::Posted->value, $by, $version);
                $reply = $this->readBack($parts, $sent);

                if ($reply->state === 'REJECTED') {
                    $this->history->recordSent($parts['location'], $parts['id'], $comment, ReplyState::Posted->value, ReplyHistory::REJECTED, $by, $version);
                }

                // A read-back that outlasts the lock can let a later change through, whose outcome stands
                $latest = $this->requests->stands($review, $number);
                $stored = $latest && $this->keep($parts, $reply);

                if ($approved && $latest) {
                    $reply->state === 'REJECTED'
                        ? $this->approval->returned($parts['location'], $parts['id'], $comment)
                        : $this->approval->posted($parts['location'], $parts['id'], $comment);
                }

                if ($reply->state === 'REJECTED') {
                    $why = $reply->policyViolation === null ? 'no policy was named' : 'the policy violation is '.$reply->policyViolation;

                    return new ReplyResult(ReplyAction::Post, ReplyStatus::Rejected, 'Google took the reply, then rejected it: '.$why.'.', $reply, $stored);
                }

                $pending = $reply->state === 'PENDING' ? ' It is waiting for Google to review it.' : '';

                return new ReplyResult(ReplyAction::Post, ReplyStatus::Sent, 'Google took the reply.'.$pending, $reply, $stored);
            };

            // Held from the check to the record of it, so the reply is not returned or edited while it goes
            return $approved ? $this->approval->exclusive($parts['location'], $parts['id'], $send) : $send();
        });

        return $this->noted($result, $parts, $comment, $by, $version);
    }

    /**
     * Delete the reply to a review.
     *
     * @param  string  $review  The review's resource name, `accounts/1/locations/2/reviews/3`.
     * @param  int  $attempt  Which try this is.
     * @param  bool  $queue  Whether a rate-limited attempt is queued again here.
     * @param  ?string  $by  The user who asked, carried to a queued retry so it can check them again.
     * @param  ?int  $request  The number a queued retry was asked with; null for a new change, which is numbered here.
     */
    public function delete(
        string $review,
        int $attempt = 1,
        // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
        // tests that omit the argument read the default.
        // @pest-mutate-ignore: TrueToFalse
        bool $queue = true,
        ?string $by = null,
        ?int $request = null,
    ): ReplyResult {
        $parts = self::parts($review);

        if ($parts === null) {
            return self::invalid(ReplyAction::Delete, 'The review "'.$review.'" is not a Google review name like accounts/1/locations/2/reviews/3.');
        }

        $result = $this->ordered(ReplyAction::Delete, $parts, $review, $request, $attempt, function () use ($parts, $review, $attempt, $queue, $by, $request): ReplyResult {
            $blocked = $this->blocked(ReplyAction::Delete, $parts['account'], $review);

            if ($blocked instanceof ReplyResult) {
                return $blocked;
            }

            $number = $request ?? $this->requests->begin($review);

            try {
                $this->reviews->deleteReply($review);
            } catch (ApiException $apiException) {
                return $this->failed(ReplyAction::Delete, $apiException, $parts, $review, '', $attempt, $queue, $by, $number, null);
            }

            $this->requests->wrote($review, $number);
            $deleted = $this->store->find($parts['location'], $parts['id'])?->replyComment;
            $this->history->recordSent($parts['location'], $parts['id'], $deleted, ReplyState::Posted->value, ReplyHistory::DELETED, $by);
            $this->store->deleteReply($parts['location'], $parts['id'], $this->now());

            return new ReplyResult(ReplyAction::Delete, ReplyStatus::Deleted, 'Google deleted the reply.', null, true);
        });

        return $this->noted($result, $parts, null, $by, null);
    }

    /**
     * The seconds to wait before a retry.
     *
     * @param  int  $attempt  The try that was just refused, counting from 1.
     * @param  bool  $daily  Whether Google refused for a per-day quota.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: FalseToTrue
    public static function backoff(int $attempt, bool $daily = false): int
    {
        if ($daily) {
            return self::DAILY_BACKOFF_SECONDS;
        }

        return self::BACKOFF_SECONDS[min(max($attempt, 1), count(self::BACKOFF_SECONDS)) - 1];
    }

    /**
     * A review's name taken apart.
     *
     * @return ?array{account: string, location: string, id: string}
     */
    public static function parts(string $review): ?array
    {
        if (preg_match('~\A(accounts/[0-9]+)/(locations/[0-9]+)/reviews/([^/\s]+)\z~', $review, $match) !== 1) {
            return null;
        }

        return ['account' => $match[1], 'location' => $match[2], 'id' => $match[3]];
    }

    /**
     * The state of the reply the stored review holds, or null where it holds none.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     */
    private function replaced(array $parts): ?string
    {
        return $this->store->find($parts['location'], $parts['id'])?->replyComment === null ? null : ReplyState::Posted->value;
    }

    /**
     * Run one attempt as the latest change to the review's reply, one attempt at a time.
     *
     * A new change takes a number only as it is written to Google, so a change that sends nothing replaces
     * nothing. A queued retry keeps its own. A retry a later change has replaced is not sent, nor is one for a review
     * no longer stored, so old wording is never put over a newer reply and a deleted reply is not brought
     * back. Attempts on one review take turns, so the number is read and the send follows with no other
     * between them. A queued retry that gets no turn is tried again.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     * @param  int  $try  Which try this is.
     * @param  Closure(): ReplyResult  $attempt  Sends the change.
     */
    private function ordered(ReplyAction $action, array $parts, string $review, ?int $request, int $try, Closure $attempt): ReplyResult
    {
        try {
            // The lock's lifetime only matters when a process dies holding it, which no test can wait out
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            $lifetime = 120;

            /** @var ReplyResult $result */
            $result = Cache::lock(ReplyRequests::lockKey($review), $lifetime)->block($this->lockWait, function () use ($action, $parts, $review, $request, $attempt): ReplyResult {
                // A review deleted since, even one stored again by now, is not the reading this change was asked for
                $closed = $request === null ? null : $this->requests->closed($review);

                if ($closed !== null) {
                    $why = $closed === ReplyHistory::REMOVED ? 'Google removed the review' : 'the review expired here';

                    return new ReplyResult($action, ReplyStatus::Gone, 'After the queued '.$action->value.' was asked for, '.$why.', so it was not sent.', closedAs: $closed);
                }

                if ($request !== null && ! $this->requests->isCurrent($review, $request)) {
                    return new ReplyResult($action, ReplyStatus::Superseded, 'A later change to this reply replaced the queued '.$action->value.', so it was not sent.');
                }

                if ($request !== null && ! $this->store->find($parts['location'], $parts['id']) instanceof StoredReview) {
                    return new ReplyResult($action, ReplyStatus::Gone, 'The review is no longer stored, because it expired or Google removed it, so the queued '.$action->value.' was not sent.');
                }

                return $attempt();
            });

            return $result;
        } catch (LockTimeoutException) {
            // Only a queued retry names the seconds to its next try
            return new ReplyResult($action, ReplyStatus::Busy, 'Another change to this reply is being sent. Try again in a moment.', retryIn: $request === null ? null : self::backoff($try));
        }
    }

    /**
     * Record what became of a change Google did not make, so the history never leaves it to look sent.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     */
    private function noted(ReplyResult $result, array $parts, ?string $comment, ?string $by, ?int $version): ReplyResult
    {
        $became = match ($result->status) {
            ReplyStatus::Superseded => ReplyHistory::SUPERSEDED,
            // A change dropped because the review was deleted says which way it went
            ReplyStatus::Gone => $result->closedAs ?? ReplyHistory::CANCELED,
            ReplyStatus::Blocked => ReplyHistory::CANCELED,
            ReplyStatus::Refused, ReplyStatus::Unverified, ReplyStatus::Unavailable => ReplyHistory::FAILED,
            // A retry waiting for another turn has no outcome yet
            ReplyStatus::Busy => $result->retryIn === null ? ReplyHistory::CANCELED : null,
            default => null,
        };

        if ($became !== null) {
            $this->history->recordSent($parts['location'], $parts['id'], $comment, null, $became, $by, $version);
        }

        return $result;
    }

    /**
     * The result of an attempt the account's silo does not let through, or null where it may be sent.
     *
     * Asked on every attempt, a queued retry's included, immediately before the write.
     */
    private function blocked(ReplyAction $action, string $account, string $review): ?ReplyResult
    {
        $decision = $this->gate->forReply($account);

        if ($decision->allowed) {
            return null;
        }

        Log::warning('A reply '.$action->value.' for '.$review.' was not sent: '.$decision->reason);

        return new ReplyResult($action, ReplyStatus::Blocked, $decision->reason);
    }

    private static function invalid(ReplyAction $action, string $message): ReplyResult
    {
        return new ReplyResult($action, ReplyStatus::Invalid, $message);
    }

    /**
     * Turn a failure into a result, queueing the attempt again where a rate limit caused it.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     */
    private function failed(ReplyAction $action, ApiException $failure, array $parts, string $review, string $comment, int $attempt, bool $queue, ?string $by, int $number, ?int $version): ReplyResult
    {
        if ($failure instanceof RateLimitedException) {
            $wait = self::backoff($attempt, $failure->daily);

            if ($queue) {
                // Such a queue would try again at once, inside this attempt's lock, or not at all
                if (! RetryReviewReply::canWait()) {
                    Log::warning('A rate-limited reply '.$action->value.' needs a queue connection that stores jobs for a worker: '.$review);

                    return new ReplyResult($action, ReplyStatus::Unavailable, 'Google asked to slow down, and no queue here can try again later, so the '.$action->value.' was not sent. Try again in '.$wait.' seconds.');
                }

                RetryReviewReply::again($action, $review, $comment, $attempt + 1, $wait, $by, $number, $version);
            }

            return new ReplyResult($action, ReplyStatus::Retry, 'Google asked to slow down, so the attempt will be retried in '.$wait.' seconds.', retryIn: $wait);
        }

        if ($failure instanceof UnavailableException) {
            return new ReplyResult($action, ReplyStatus::Unavailable, 'Google could not be reached or turned the sign-in down: '.$failure->getMessage());
        }

        // The reason Google gives rides in the message, taken from the error's details
        if (str_contains($failure->getMessage(), 'LOCATION_VERIFICATION_REQUIRED')) {
            return new ReplyResult($action, ReplyStatus::Unverified, 'This Business Profile is not verified ('.$parts['location'].'), so Google does not take replies for it. Verify the profile, then send the reply again.');
        }

        return new ReplyResult($action, ReplyStatus::Refused, 'Google refused the '.$action->value.': '.$failure->getMessage());
    }

    /**
     * The reply with the state and policy violation Google holds for it.
     *
     * Falls back to Google's own answer to the write where the review is not on the
     * first pages of its listing's reviews, or the list cannot be read.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     */
    private function readBack(array $parts, ReviewReply $sent): ReviewReply
    {
        $token = null;
        $stop = Date::now()->getTimestamp() + self::READ_BACK_SECONDS;

        try {
            // Counting the other way never ends the loop, so the mutant times out and no test can say it died
            // @pest-mutate-ignore: PostIncrementToPostDecrement
            for ($page = 0; $page < self::READ_BACK_PAGES && Date::now()->getTimestamp() < $stop; $page++) {
                $reviews = $this->reviews->page($parts['account'], $parts['location'], $token, self::READ_BACK_PAGE_SIZE, maxWait: self::READ_BACK_MAX_WAIT);

                foreach ($reviews->reviews as $review) {
                    if ($review->reviewId === $parts['id'] && $review->reply instanceof ReviewReply) {
                        return $review->reply;
                    }
                }

                if ($reviews->nextPageToken === '') {
                    break;
                }

                $token = $reviews->nextPageToken;
            }
        } catch (ApiException $apiException) {
            Log::warning('The reply to '.$parts['location'].'/reviews/'.$parts['id'].' was sent, but its state could not be read back: '.$apiException->getMessage());
        }

        return $sent;
    }

    /**
     * Put the reply on the stored review.
     *
     * @param  array{account: string, location: string, id: string}  $parts
     * @return bool Whether the review is stored and now carries the reply.
     */
    private function keep(array $parts, ReviewReply $reply): bool
    {
        $held = $this->store->find($parts['location'], $parts['id']);

        if (! $held instanceof StoredReview) {
            return false;
        }

        $from = new StoredReview(
            $held->location,
            $held->reviewId,
            $held->rating,
            $held->createdAt,
            $held->updatedAt,
            replyComment: $reply->comment,
            replyUpdatedAt: $this->time($reply->updateTime),
            replyState: $reply->state,
            replyPolicyViolation: $reply->policyViolation,
            replyUpdatedNanos: preg_match('/\.\d{6}(\d{1,3})/', (string) $reply->updateTime, $match) === 1 ? (int) str_pad($match[1], 3, '0') : 0,
        );

        return $this->store->save($held->withReply($from), $this->now());
    }

    private function time(?string $text): ?DateTimeImmutable
    {
        if ($text === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($text);
        } catch (Exception) {
            return null;
        }
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface(Date::now());
    }
}
