<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

/**
 * Where the import of one listing stands, and what it has counted.
 */
final readonly class ListingResult
{
    public const string PENDING = 'pending';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /**
     * @param  string  $account  The account group, `accounts/123`.
     * @param  string  $listing  The listing, `locations/456`.
     * @param  string  $status  `pending`, `done` or `failed`.
     * @param  int  $seen  Distinct reviews Google returned.
     * @param  int  $retained  Those whose current version is stored.
     * @param  int  $skipped  Those whose version was purged and may not be stored again.
     * @param  int  $unusable  Those Google gave no star rating or no time for, which cannot be stored.
     * @param  ?int  $total  The listing's review count as Google gives it, or null when it gives none.
     * @param  ?string  $reason  Why a listing failed.
     */
    public function __construct(
        public string $account,
        public string $listing,
        public string $status,
        public int $seen,
        public int $retained,
        public int $skipped,
        public int $unusable,
        public ?int $total,
        public ?string $reason,
    ) {}

    /**
     * Whether a listing read to the end gave a different count than Google states.
     */
    public function differs(): bool
    {
        return $this->status === self::DONE && $this->total !== null && $this->total !== $this->seen;
    }
}
