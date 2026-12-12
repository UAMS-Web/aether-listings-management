<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Notifications;

/**
 * How an attempt to set up an account's notifications ended.
 */
enum SetupStatus: string
{
    /** The review types were added, and Google's setting read back as wanted. */
    case Added = 'added';

    /** The account already sent both review types to the topic. Nothing was written. */
    case Unchanged = 'unchanged';

    /** The account names another topic, which was left in place. */
    case Conflict = 'conflict';

    /** The silo that owns the account is not live on the production host. Nothing was written. */
    case Blocked = 'blocked';

    /** The topic is not configured, Google refused, or the setting did not read back as wanted. */
    case Failed = 'failed';

    /**
     * Whether Google's setting was changed.
     */
    public function changed(): bool
    {
        return $this === self::Added;
    }
}
