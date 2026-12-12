<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

use DateTimeImmutable;

/**
 * A review store that lasts as long as the object does, for tests.
 */
final class InMemoryReviewStore implements ReviewStore
{
    /** @var array<string, array<string, array{review: StoredReview, storedAt: string, replyStoredAt: ?string}>> Versions by review, then by update time. */
    private array $reviews = [];

    /** @var array<string, ReviewState> Workflow state by review. */
    private array $states = [];

    /** @var array<string, string> The reply version deleted up to, by review. */
    private array $deleted = [];

    /** @var array<string, string> When that deletion was last confirmed, by review. */
    private array $deletedAt = [];

    /** @var array<string, ?array{location: string, reviewId: string}> Reviews with a reply state in doubt. */
    private array $conflicted = [];

    /** @var list<string> Hashes of purged versions. */
    private array $purged = [];

    public function __construct(private readonly RetentionPolicy $retention) {}

    public function save(StoredReview $review, DateTimeImmutable $now): bool
    {
        $key = $this->key($review->location, $review->reviewId);
        $versions = $this->versions($review->location, $review->reviewId);
        $index = ReviewMerge::same($versions, $review);
        $same = $index === null ? null : $versions[$index];

        // A purged version stays out while there is a limit, unless it was stored again while there was none
        if ($same === null && in_array(CopyHash::review($review), $this->purged, true) && $this->retention->days() !== null) {
            return false;
        }

        $newest = $versions === [] ? null : $versions[count($versions) - 1];
        $held = $newest instanceof StoredReview ? $this->reviews[$key][$newest->version()] : null;
        $merge = ReviewMerge::of($review, $same, $newest, $this->deleted[$key] ?? '');
        $storedAt = Timestamps::text($now);
        $replyStoredAt = null;

        // The same version may be named anew, where its nanoseconds were not known before
        if ($same instanceof StoredReview) {
            $storedAt = $this->reviews[$key][$same->version()]['storedAt'];
            // A reply neither carried here nor read again keeps its age
            $replyStoredAt = $merge->brought ? null : $this->reviews[$key][$same->version()]['replyStoredAt'];
            unset($this->reviews[$key][$same->version()]);
        }

        $this->reviews[$key][$merge->row->version()] = [
            'review' => $merge->row,
            'storedAt' => $storedAt,
            'replyStoredAt' => $merge->carried && $held !== null ? $held['replyStoredAt'] ?? $held['storedAt'] : $replyStoredAt,
        ];

        if ($merge->newest instanceof StoredReview && $held !== null) {
            $this->reviews[$key][$merge->newest->version()] = [
                'review' => $merge->newest,
                'storedAt' => $held['storedAt'],
                'replyStoredAt' => $merge->replaced ? null : $held['replyStoredAt'],
            ];
        }

        if ($merge->conflict !== null) {
            $this->conflicted[$key] = $merge->conflict ? ['location' => $review->location, 'reviewId' => $review->reviewId] : null;
        }

        return true;
    }

    public function deleteReply(string $location, string $reviewId, DateTimeImmutable $confirmedAt, ?StoredReview $deleted = null): void
    {
        $key = $this->key($location, $reviewId);
        $known = $deleted?->replyVersionCeiling() ?? '';
        $through = max($known === '' ? Timestamps::text($confirmedAt).'000' : $known, $this->deleted[$key] ?? '');

        foreach ($this->reviews[$key] ?? [] as $version => $row) {
            if ($row['review']->replyVersion() <= $through) {
                $this->reviews[$key][$version] = ['review' => $row['review']->withReply(null)] + $row;
            }
        }

        $current = $this->find($location, $reviewId);

        if ($current instanceof StoredReview && $current->replyComment === null) {
            $this->conflicted[$key] = null;
        }

        $this->deleted[$key] = $through;
        // The deletion is remembered from when it was confirmed, whatever the reply's age
        $this->deletedAt[$key] = max(Timestamps::text($confirmedAt), $this->deletedAt[$key] ?? '');
    }

    public function conflicts(): array
    {
        return array_values(array_filter($this->conflicted));
    }

    public function resolveReply(StoredReview $fresh): bool
    {
        $key = $this->key($fresh->location, $fresh->reviewId);
        $current = $this->find($fresh->location, $fresh->reviewId);

        if (! $current instanceof StoredReview) {
            return false;
        }

        if ($fresh->replyComment !== null) {
            if ($current->compareReply($fresh) !== 0) {
                return false;
            }

            $this->reviews[$key][$current->version()]['review'] = $current->withReply($fresh);
        }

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

    public function ids(string $location): array
    {
        $ids = [];

        foreach ($this->reviews as $versions) {
            foreach ($versions as $row) {
                if ($row['review']->location === $location) {
                    $ids[$row['review']->reviewId] = $row['review']->reviewId;
                }
            }
        }

        sort($ids);

        return $ids;
    }

    public function delete(string $location, string $reviewId): void
    {
        $key = $this->key($location, $reviewId);

        unset($this->reviews[$key], $this->states[$key], $this->deleted[$key], $this->deletedAt[$key], $this->conflicted[$key]);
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

            // A reply kept from an earlier copy goes when that copy would have
            foreach ($this->reviews[$key] as $version => $row) {
                if ($row['replyStoredAt'] !== null && $row['replyStoredAt'] <= $cutoff) {
                    $this->reviews[$key][$version]['review'] = $row['review']->withReply(null);
                    $this->reviews[$key][$version]['replyStoredAt'] = null;
                }
            }

            // A review with no version left takes its state with it; a confirmed reply deletion is kept
            if ($this->reviews[$key] === []) {
                unset($this->reviews[$key], $this->states[$key], $this->conflicted[$key]);
            }
        }

        // A deletion recorded for a review with nothing stored is forgotten after the limit
        foreach ($this->deletedAt as $key => $confirmed) {
            if (($this->reviews[$key] ?? []) === [] && $confirmed <= $cutoff) {
                unset($this->deleted[$key], $this->deletedAt[$key]);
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
