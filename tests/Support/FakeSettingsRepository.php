<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Statamic\Addons\SettingsRepository;
use Statamic\Contracts\Addons\Settings;
use Statamic\Facades\Addon;

/**
 * Add-on settings held in memory, so parallel tests share no settings file.
 */
final class FakeSettingsRepository extends SettingsRepository
{
    /**
     * @param  array<array-key, mixed>  $values  The saved settings.
     */
    public function __construct(private array $values = []) {}

    public function find(string $addon): Settings
    {
        return $this->make(Addon::get($addon), $this->values);
    }

    public function save(Settings $settings): bool
    {
        $this->values = $settings->raw();

        return true;
    }

    public function delete(Settings $settings): bool
    {
        return true;
    }
}
