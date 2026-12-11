<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

/**
 * What an import set out to read.
 */
final readonly class Plan
{
    /**
     * @param  int  $listings  The listings to be read.
     * @param  int  $unmatched  The listings Google holds that the site does not sync, which are left out.
     * @param  array<string, string>  $refused  Account group => why its listings could not be read.
     */
    public function __construct(
        public int $listings,
        public int $unmatched,
        public array $refused,
    ) {}
}
