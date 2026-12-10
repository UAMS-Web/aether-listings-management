<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\PerformanceOnlyTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\ReviewsOnlyTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\Support\StorageTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase;

// The root of Integration boots with both feature switches off; each folder switches on what it tests
pest()->extend(TestCase::class)->in('Integration/*Test.php');
pest()->extend(StorageTestCase::class)->in('Integration/Storage');
pest()->extend(ReviewsOnlyTestCase::class)->in('Integration/ReviewsOnly');
pest()->extend(PerformanceOnlyTestCase::class)->in('Integration/PerformanceOnly');
