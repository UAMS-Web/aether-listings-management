<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * One page of search terms. Ask again with the token for the next page.
 */
final readonly class SearchKeywordPage
{
    /**
     * @param  list<SearchKeyword>  $keywords  The terms on this page.
     * @param  string  $nextPageToken  The token for the next page; empty on the last.
     */
    public function __construct(
        public array $keywords,
        public string $nextPageToken,
    ) {}
}
