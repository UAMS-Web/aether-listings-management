<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

/**
 * Where the modes saved in the Control Panel are kept. A saved mode wins over
 * the configured one. Rebind it where the app runs on more than one server and
 * their storage is not shared.
 */
interface ModeStore
{
    /**
     * @return ?array<array-key, string> Silo name => mode, empty when none is saved, or null where what was saved cannot be read.
     */
    public function all(): ?array;

    /**
     * Replace the saved modes.
     *
     * @param  array<array-key, string>  $modes  Silo name => mode.
     */
    public function save(array $modes): void;
}
