<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReviewReply;

/**
 * What became of one attempt to change a review's reply, written for a person.
 */
final readonly class ReplyResult
{
    /**
     * @param  ReplyAction  $action  What was attempted.
     * @param  ReplyStatus  $status  How it ended.
     * @param  string  $message  Why, in words a person can act on.
     * @param  ?ReviewReply  $reply  The reply as Google now holds it, where the attempt changed it.
     * @param  bool  $stored  Whether the stored review now carries that reply.
     * @param  ?int  $retryIn  For a retry, the seconds before the next attempt.
     * @param  ?string  $closedAs  For a retry dropped because its review was deleted, `ReplyHistory::EXPIRED` or `ReplyHistory::REMOVED`.
     */
    public function __construct(
        public ReplyAction $action,
        public ReplyStatus $status,
        public string $message,
        public ?ReviewReply $reply = null,
        // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
        // tests that omit the argument read the default.
        // @pest-mutate-ignore: FalseToTrue
        public bool $stored = false,
        public ?int $retryIn = null,
        public ?string $closedAs = null,
    ) {}
}
