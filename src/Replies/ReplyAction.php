<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

/**
 * What is done to a review's public reply.
 */
enum ReplyAction: string
{
    /** Create the reply, or replace the one there is. */
    case Post = 'post';

    /** Remove the reply. */
    case Delete = 'delete';
}
