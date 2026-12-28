<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Console;

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;

/**
 * Says before a run by hand that a live silo writes nothing here, and why.
 */
trait WarnsOffProduction
{
    private function warnOffProduction(Silos $silos, ProductionCheck $production): void
    {
        $reason = $silos->capReason();

        if ($reason !== '') {
            $this->warn(trim('A live silo runs as a dry run here: '.$reason.'. '.$production->fix));
        }
    }
}
