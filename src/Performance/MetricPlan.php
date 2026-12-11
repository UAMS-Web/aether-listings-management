<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Performance;

/**
 * What planning a metrics run found.
 */
final readonly class MetricPlan
{
    /**
     * @param  int  $listings  The listings to be read.
     * @param  int  $unmatched  The listings left out as not synced.
     * @param  array<string, string>  $refused  Account group => why its listings could not be read.
     */
    public function __construct(
        public int $listings,
        public int $unmatched,
        public array $refused,
    ) {}
}
