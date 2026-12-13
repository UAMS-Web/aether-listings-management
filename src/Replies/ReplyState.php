<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

/**
 * Where a reply stands on the approval path.
 */
enum ReplyState: string
{
    /** Being written, or returned by an approver. */
    case Draft = 'draft';

    /** Waiting for someone else to approve it. */
    case Submitted = 'submitted';

    /** Approved, and the only state a reply is sent to Google from. */
    case Approved = 'approved';

    /** Google took it. */
    case Posted = 'posted';
}
