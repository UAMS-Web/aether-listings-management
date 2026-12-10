<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * A review store that lasts as long as the object does, for tests.
 */
final class InMemoryReviewStore implements ReviewStore
{
    /** @var array<string, array<string, array{review: StoredReview, storedAt: string}>> Versions by review, then by update time. */
    private array $reviews = [];

    /** @var array<string, ReviewState> Workflow state by review. */
    private array $states = [];

    /** @var list<string> Hashes of purged versions. */
    private array $purged = [];

    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(StoredReview $review, DateTimeImmutable $now): bool
    {
        $key = $this->key($review->location, $review->reviewId);
        $version = Timestamps::text($review->updatedAt);

        // A purged version stays out while there is a limit, unless it was stored again while there was none
        if (! isset($this->reviews[$key][$version]) && in_array(CopyHash::review($review), $this->purged, true) && $this->retention->days() !== null) {
            return false;
        }

        $this->reviews[$key][$version] = [
            'review' => $review,
            'storedAt' => $this->reviews[$key][$version]['storedAt'] ?? Timestamps::text($now),
        ];

        return true;
    }

    public function find(string $location, string $reviewId): ?StoredReview
    {
        $versions = $this->versions($location, $reviewId);

        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    public function versions(string $location, string $reviewId): array
    {
        $versions = $this->reviews[$this->key($location, $reviewId)] ?? [];
        ksort($versions);

        return array_column($versions, 'review');
    }

    public function state(string $location, string $reviewId): ReviewState
    {
        return $this->states[$this->key($location, $reviewId)] ?? new ReviewState;
    }

    public function saveState(string $location, string $reviewId, ReviewState $state): bool
    {
        $key = $this->key($location, $reviewId);

        if (! isset($this->reviews[$key])) {
            return false;
        }

        $this->states[$key] = $state;

        return true;
    }

    public function delete(string $location, string $reviewId): void
    {
        $key = $this->key($location, $reviewId);

        unset($this->reviews[$key], $this->states[$key]);
    }

    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->retention->days();

        if ($days === null) {
            return 0;
        }

        $cutoff = Timestamps::cutoff($now, $days);
        $count = 0;

        foreach ($this->reviews as $key => $versions) {
            foreach ($versions as $version => $row) {
                if ($row['storedAt'] <= $cutoff) {
                    $this->purged[] = CopyHash::review($row['review']);
                    unset($this->reviews[$key][$version]);
                    $count++;
                }
            }

            // A review with no version left takes its state with it
            if ($this->reviews[$key] === []) {
                unset($this->reviews[$key], $this->states[$key]);
            }
        }

        return $count;
    }

    /**
     * The array key for one review.
     */
    private function key(string $location, string $reviewId): string
    {
        return serialize([$location, $reviewId]);
    }
}
