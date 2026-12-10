<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * How often one search term showed a listing in a month range. Google gives
 * either the count or, for a rare term, only the bound it is under.
 */
final readonly class SearchKeyword
{
    /**
     * @param  string  $keyword  The search term, lower case.
     * @param  ?int  $value  The count, or null when Google gives a threshold instead.
     * @param  ?int  $threshold  The count is below this, or null when Google gives the count.
     */
    public function __construct(
        public string $keyword,
        public ?int $value,
        public ?int $threshold,
    ) {}
}
