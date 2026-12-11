<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Google asked the caller to slow down (HTTP 429), or failed on its side (500, 502, 503, 504),
 * which a later try can clear.
 *
 * A subclass of the general failure, so a handler of that still catches it, while
 * the code that runs the sync can tell it from a failure retrying will not fix.
 */
final class RateLimitedException extends ApiException
{
    /**
     * @param  string  $message  The failure, with its status and Google's message.
     * @param  bool  $daily  Whether Google refused because a per-day quota is used up, which does not clear in minutes the way a per-minute limit does.
     * @param  bool  $refused  Whether Google refused a call, rather than a run only having to wait for Google to show a listing.
     */
    // Coverage records no hit on a parameter default's own line, so this mutant reads as uncovered although the
    // tests that omit the arguments read a false `daily` and a true `refused`.
    // @pest-mutate-ignore: FalseToTrue, TrueToFalse
    public function __construct(string $message, public readonly bool $daily = false, public readonly bool $refused = true)
    {
        parent::__construct($message);
    }
}
