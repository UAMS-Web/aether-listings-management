<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use DateTimeImmutable;

/**
 * The reply being written and approved for one review.
 */
final readonly class ReplyDraft
{
    /**
     * @param  ReplyState  $state  Where it stands.
     * @param  string  $comment  The reply text.
     * @param  list<string>  $authors  Every user who wrote any of this text, none of whom may approve it.
     * @param  string  $writtenBy  The user who last wrote it.
     * @param  ?string  $submittedBy  The user who submitted it, confirming the checklist.
     * @param  ?DateTimeImmutable  $submittedAt  When they did.
     * @param  ?string  $approvedBy  The user who approved it.
     * @param  ?DateTimeImmutable  $approvedAt  When they did.
     * @param  string  $reviewHash  What the review said when the reply was written.
     * @param  int  $version  Counts every change, so a person acts only on what they were shown.
     */
    public function __construct(
        public ReplyState $state,
        public string $comment,
        public array $authors,
        public string $writtenBy,
        public ?string $submittedBy,
        public ?DateTimeImmutable $submittedAt,
        public ?string $approvedBy,
        public ?DateTimeImmutable $approvedAt,
        public string $reviewHash,
        public int $version,
    ) {}
}
