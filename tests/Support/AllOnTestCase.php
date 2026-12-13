<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Illuminate\Foundation\Application;

/**
 * Boots the add-on with every feature switched on.
 */
class AllOnTestCase extends StorageTestCase
{
    /**
     * Switch the sync on as well, before the provider boots.
     *
     * @param  Application  $app  The application being configured.
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('aether-listings-management.sync.enabled', true);
    }
}
