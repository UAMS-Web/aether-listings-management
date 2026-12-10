<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use UAMSWeb\Aether\People\ListingsManagement\Storage\RetentionPolicy;

/**
 * A retention limit a test sets and changes.
 */
final class FixedRetention implements RetentionPolicy
{
    public function __construct(public ?int $limit = 30) {}

    public function days(): ?int
    {
        return $this->limit;
    }
}
