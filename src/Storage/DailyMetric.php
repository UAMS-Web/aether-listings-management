<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

/**
 * One performance figure Google reported for a location on one day.
 */
final readonly class DailyMetric
{
    /**
     * @param  string  $location  The location resource name.
     * @param  string  $metric  Google's metric name.
     * @param  string  $date  The day measured, `YYYY-MM-DD`.
     * @param  int  $value  The figure.
     */
    public function __construct(
        public string $location,
        public string $metric,
        public string $date,
        public int $value,
    ) {}
}
