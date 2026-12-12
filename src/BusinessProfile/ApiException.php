<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

use RuntimeException;

/**
 * A Google API call failed: the token exchange or a Business Profile request.
 *
 * The message carries the HTTP status and Google's own message only, never a
 * credential or a token.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  string  $message  The failure, with its status and Google's message.
     * @param  int  $status  The HTTP status Google answered with, or 0 where there is none.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the argument read the default.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public function __construct(string $message = '', public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
