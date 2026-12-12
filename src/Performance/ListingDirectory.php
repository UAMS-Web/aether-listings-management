<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

/**
 * The listings whose statistics are kept, with the entries and service lines each belongs to.
 */
interface ListingDirectory
{
    /**
     * @return list<ListingInfo> Every synced listing, whoever may see it.
     */
    public function listings(): array;
}
