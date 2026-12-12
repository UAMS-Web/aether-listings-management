<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Import;

use DateTimeImmutable;
use Exception;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Review;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * A review as Google returns it, turned into the version the store keeps.
 */
final readonly class ReviewMapper
{
    /**
     * A review as it is stored, or null where it lacks what a stored review needs.
     *
     * @param  string  $listing  The listing, `locations/456`.
     * @param  array<array-key, mixed>  $row  The listing's row: its entries.
     */
    public function stored(Review $review, string $listing, array $row): ?StoredReview
    {
        $edited = $this->time($review->updateTime) instanceof DateTimeImmutable ? $review->updateTime : $review->createTime;
        $updated = $this->time($edited);

        if ($review->rating === null || $review->reviewId === '' || ! $updated instanceof DateTimeImmutable) {
            return null;
        }

        $provider = $row['provider_entry_id'] ?? null;

        return new StoredReview(
            $listing,
            $review->reviewId,
            $review->rating,
            $this->time($review->createTime) ?? $updated,
            $updated,
            $review->comment === '' ? null : $review->comment,
            $review->reviewer->displayName,
            $review->reviewer->photoUrl,
            $review->reply?->comment,
            $this->time($review->reply?->updateTime),
            $review->reply?->state,
            $review->reply?->policyViolation,
            Values::str($row['location_entry_id'] ?? null),
            $provider === null ? null : Values::str($provider),
            $review->reviewer->anonymous,
            $this->nanos($edited),
            $this->nanos($review->reply?->updateTime),
        );
    }

    /**
     * The time a review was last edited: its update time, or its creation time before any edit.
     */
    public function edited(Review $review): ?DateTimeImmutable
    {
        return $this->time($review->updateTime) ?? $this->time($review->createTime);
    }

    /**
     * Google's RFC 3339 text as a time, or null when there is none or it cannot be read.
     */
    private function time(?string $text): ?DateTimeImmutable
    {
        if (! $text) {
            return null;
        }

        try {
            return new DateTimeImmutable($text);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * The nanoseconds Google's text gives past the microsecond, which a time does not hold.
     */
    private function nanos(?string $text): int
    {
        return preg_match('/\.\d{6}(\d{1,3})/', (string) $text, $match) === 1 ? (int) str_pad($match[1], 3, '0') : 0;
    }
}
