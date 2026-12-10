<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\BusinessProfile;

/**
 * Who wrote a review. Google gives no name or photo for an anonymous author.
 */
final readonly class Reviewer
{
    /**
     * @param  ?string  $displayName  The author's name, or null when Google gives none.
     * @param  ?string  $photoUrl  The author's profile photo, or null when Google gives none.
     * @param  bool  $anonymous  Whether the author chose to stay anonymous.
     */
    public function __construct(
        public ?string $displayName,
        public ?string $photoUrl,
        public bool $anonymous,
    ) {}
}
