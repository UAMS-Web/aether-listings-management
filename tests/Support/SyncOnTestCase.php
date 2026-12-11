<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Illuminate\Foundation\Application;

/**
 * Boots the add-on with the listing sync switched on.
 */
abstract class SyncOnTestCase extends ListingsTestCase
{
    /**
     * Switch the sync on before the provider boots, over an in-memory database.
     *
     * @param  Application  $app  The application being configured.
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('aether-listings-management.sync.enabled', true);
    }
}
