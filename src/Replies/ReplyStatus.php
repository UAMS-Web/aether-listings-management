<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

/**
 * How an attempt to change a reply ended.
 */
enum ReplyStatus: string
{
    /** Google took the reply. It may still be waiting for Google's review. */
    case Sent = 'sent';

    /** Google took the deletion. */
    case Deleted = 'deleted';

    /** Google took the reply, then rejected it for a policy reason. */
    case Rejected = 'rejected';

    /** The reply was refused before anything was sent: it is empty, too long, or names no review. */
    case Invalid = 'invalid';

    /** Google refused because the listing is not verified. A retry cannot clear it. */
    case Unverified = 'unverified';

    /** Google asked to slow down. The attempt is queued again. */
    case Retry = 'retry';

    /** Google could not be reached or turned the sign-in down. Nothing was queued. */
    case Unavailable = 'unavailable';

    /** The silo that owns the account is not live on the production host, so nothing was sent. */
    case Blocked = 'blocked';

    /** A later change to the same reply replaced this one before it was sent. */
    case Superseded = 'superseded';

    /** The review is no longer stored, because it expired or Google removed it, so nothing was sent. */
    case Gone = 'gone';

    /** Another change to the same reply held its turn too long, so nothing was sent. */
    case Busy = 'busy';

    /** Google refused for another reason. */
    case Refused = 'refused';

    /**
     * Whether Google changed the review's reply.
     */
    public function changed(): bool
    {
        return match ($this) {
            self::Sent, self::Deleted, self::Rejected => true,
            self::Invalid, self::Blocked, self::Superseded, self::Gone, self::Unverified, self::Retry, self::Unavailable, self::Busy, self::Refused => false,
        };
    }
}
