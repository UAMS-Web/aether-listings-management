<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase;

/**
 * An Integration test that saves entries, each in a content directory of its own.
 */
abstract class ListingsTestCase extends TestCase
{
    use PreventsSavingStacheItemsToDisk {
        preventSavingStacheItemsToDisk as private preventSavingTo;
    }

    /**
     * Give the test its own directory before the content stores are pointed at it,
     * so parallel workers neither share nor delete each other's entries.
     */
    protected function preventSavingStacheItemsToDisk(): void
    {
        $this->fakeStacheDirectory = Values::str($this->fakeStacheDirectory).'/'.uniqid('listings-', true);

        $this->preventSavingTo();
    }

    /**
     * Remove the test's own directory.
     */
    protected function deleteFakeStacheDirectory(): void
    {
        app('files')->deleteDirectory(Values::str($this->fakeStacheDirectory));
    }
}
