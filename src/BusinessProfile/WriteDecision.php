<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Whether a change to a live Google account may be sent, and if not, why.
 */
final readonly class WriteDecision
{
    /**
     * @param  bool  $allowed  Whether the write may be sent.
     * @param  string  $reason  Why it may not, in words a person can act on; empty when it may.
     */
    public function __construct(public bool $allowed, public string $reason = '') {}

    public static function allow(): self
    {
        return new self(true);
    }

    public static function block(string $reason): self
    {
        return new self(false, $reason);
    }
}
