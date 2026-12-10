<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

/**
 * Boots the add-on with only the performance switch on.
 */
class PerformanceOnlyTestCase extends StorageTestCase
{
    protected bool $reviews = false;
}
