<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Illuminate\Foundation\Application;
use UAMSWeb\Aether\People\ListingsManagement\Tests\TestCase;

/**
 * Boots the add-on with the review and performance switches on, over an
 * in-memory SQLite database.
 */
class StorageTestCase extends TestCase
{
    protected bool $reviews = true;

    protected bool $performance = true;

    /**
     * Switch the features on before the provider boots.
     *
     * @param  Application  $app  The application being configured.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('aether-listings-management.reviews.enabled', $this->reviews);
        $app['config']->set('aether-listings-management.performance.enabled', $this->performance);
    }
}
