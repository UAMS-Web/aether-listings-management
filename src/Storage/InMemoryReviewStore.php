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

    /** @var array<string, string> The reply version deleted up to, by review. */
    private array $deleted = [];

    /** @var array<string, ?array{location: string, reviewId: string}> Reviews with a reply state in doubt. */
    private array $conflicted = [];

    /** @var list<string> Hashes of purged versions. */
    private array $purged = [];

    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(StoredReview $review, DateTimeImmutable $now): bool
    {
        $key = $this->key($review->location, $review->reviewId);
        $version = $review->version();
        $same = $this->reviews[$key][$version] ?? null;

        // A purged version stays out while there is a limit, unless it was stored again while there was none
        if ($same === null && in_array(CopyHash::review($review), $this->purged, true) && $this->retention->days() !== null) {
            return false;
        }

        $newest = $this->find($review->location, $review->reviewId);
        $merge = ReviewMerge::of($review, $same['review'] ?? null, $newest, $this->deleted[$key] ?? '');

        $this->reviews[$key][$version] = ['review' => $merge->row, 'storedAt' => $same['storedAt'] ?? Timestamps::text($now)];

        if ($merge->newest instanceof StoredReview) {
            $this->reviews[$key][$merge->newest->version()]['review'] = $merge->newest;
        }

        if ($merge->conflict !== null) {
            $this->conflicted[$key] = $merge->conflict ? ['location' => $review->location, 'reviewId' => $review->reviewId] : null;
        }

        return true;
    }

    public function deleteReply(string $location, string $reviewId, DateTimeImmutable $confirmedAt): void
    {
        $key = $this->key($location, $reviewId);
        $current = $this->find($location, $reviewId);
        $through = max(Timestamps::text($confirmedAt).'000', $this->deleted[$key] ?? '', $current?->replyVersion() ?? '');

        if ($current instanceof StoredReview) {
            $this->reviews[$key][$current->version()]['review'] = $current->withReply(null);
        }

        $this->deleted[$key] = $through;
        $this->conflicted[$key] = null;
    }

    public function conflicts(): array
    {
        return array_values(array_filter($this->conflicted));
    }

    public function resolveReply(StoredReview $fresh): bool
    {
        $key = $this->key($fresh->location, $fresh->reviewId);
        $current = $this->find($fresh->location, $fresh->reviewId);

        if (! $current instanceof StoredReview || $fresh->replyComment === null || $current->replyVersion() !== $fresh->replyVersion()) {
            return false;
        }

        $this->reviews[$key][$current->version()]['review'] = $current->withReply($fresh);
        $this->conflicted[$key] = null;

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

        unset($this->reviews[$key], $this->states[$key], $this->deleted[$key], $this->conflicted[$key]);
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
                unset($this->reviews[$key], $this->states[$key], $this->deleted[$key], $this->conflicted[$key]);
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
