<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use DateTimeImmutable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyAcknowledgementRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The healthcare guardrail on a public reply: a warning and a short checklist, and the record that a
 * person acknowledged it. The wording lives in the language file, which compliance owns.
 */
final class ReplyGuardrail
{
    /** The location recorded for a template, where a review's record names its listing. */
    public const string TEMPLATE = 'reply-template';

    /**
     * The warning shown above the reply form.
     */
    public function warning(): string
    {
        return Values::str(__('aether-listings-management::reviews.warning'));
    }

    /**
     * The statements a person must confirm before every send, by key.
     *
     * @return array<string, string>
     */
    public function checklist(): array
    {
        $items = [];

        foreach (Values::arr(trans('aether-listings-management::reviews.checklist')) as $key => $text) {
            // A key is an int or a string already, and an array key of either stays as it is
            // @pest-mutate-ignore: RemoveStringCast
            $items[(string) $key] = Values::str($text);
        }

        return $items;
    }

    /**
     * Whether every statement was confirmed.
     *
     * @param  mixed  $confirmed  The keys the person ticked.
     */
    public function isComplete(mixed $confirmed): bool
    {
        $keys = array_keys($this->checklist());

        return $keys !== [] && array_diff($keys, array_filter(Values::arr($confirmed), is_string(...))) === [];
    }

    /**
     * Record that a person acknowledged the checklist for this wording.
     *
     * Only hashes of the reply and of the checklist are kept, so the record holds no review or reply
     * text and can outlive the review.
     *
     * @param  StoredReview  $review  The review being replied to.
     * @param  string  $by  The user.
     * @param  string  $comment  The reply about to be sent.
     * @param  DateTimeImmutable  $at  When.
     */
    public function record(StoredReview $review, string $by, string $comment, DateTimeImmutable $at): void
    {
        $this->keep($review->location, $review->reviewId, $by, $comment, $at);
    }

    /**
     * Record that a person acknowledged the checklist when saving a reply template. The record names
     * the template in place of a review, under a location no listing can have.
     */
    public function recordTemplate(int $template, string $by, string $text, DateTimeImmutable $at): void
    {
        $this->keep(self::TEMPLATE, (string) $template, $by, $text, $at);
    }

    private function keep(string $location, string $reviewId, string $by, string $comment, DateTimeImmutable $at): void
    {
        ReplyAcknowledgementRecord::query()->create([
            'location' => $location,
            'review_id' => $reviewId,
            'acknowledged_by' => $by,
            'acknowledged_at' => Timestamps::column($at),
            'reply_hash' => hash('sha256', $comment),
            'checklist_hash' => hash('sha256', implode("\n", $this->checklist())),
        ]);
    }
}
