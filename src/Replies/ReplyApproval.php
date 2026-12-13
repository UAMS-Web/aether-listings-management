<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyDraftRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The approval path of a reply: draft, submitted, approved, posted, with a return to draft.
 *
 * One switch turns it on for the whole add-on. With it on, only an approved reply is sent to Google, and
 * nobody approves a reply they wrote any of. Who may make each change is `ReviewPolicy`'s to say; this
 * class says which changes there are. Each change names the version the person was shown and is refused
 * where the reply has changed since. Every method that changes something answers null, or why it did not.
 */
final class ReplyApproval
{
    /** The refusal of a change to a reply that is not the one the person was shown. */
    public const string CHANGED = 'The reply changed while you were reading it. Read it again, then try again.';

    /** The refusal of a reply written for wording the review no longer has. */
    private const string REVIEW_CHANGED = 'The review changed after this reply was written. Read the review, then edit the reply.';

    /** The refusal of a change to a reply that is being sent, or changed by someone else. */
    private const string BUSY = 'Another change to this reply is being made. Try again in a moment.';

    /**
     * @param  int  $lockWait  The seconds a change waits for another change to the same reply to finish.
     */
    public function __construct(private readonly int $lockWait = ReviewReplies::LOCK_WAIT_SECONDS) {}

    /**
     * Run a change to one review's reply while no other change to it, or send of it, can run.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     *
     * @throws LockTimeoutException Where another change held the reply for the whole wait.
     */
    public function exclusive(string $location, string $reviewId, Closure $change): mixed
    {
        // The lifetime only matters when a process dies holding the lock, which no test can wait out
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $lifetime = 120;

        return Cache::lock('aether-listings-management:reply-approval:'.$location.':'.$reviewId, $lifetime)->block($this->lockWait, $change);
    }

    /**
     * Whether replies take the approval path.
     */
    public function required(): bool
    {
        return filter_var(config('aether-listings-management.reviews.approval'), FILTER_VALIDATE_BOOL);
    }

    /**
     * The reply held for a review, or null where none was written.
     */
    public function find(string $location, string $reviewId): ?ReplyDraft
    {
        $row = ReplyDraftRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->first()?->getAttributes();

        if ($row === null) {
            return null;
        }

        $text = static fn (mixed $value): ?string => $value === null ? null : Values::str($value);
        $version = $row['version'] ?? null;

        return new ReplyDraft(
            ReplyState::from(Values::str($row['state'] ?? null)),
            Values::str($row['comment'] ?? null),
            array_values(array_filter(Values::arr(json_decode(Values::str($row['authors'] ?? null), true)), is_string(...))),
            Values::str($row['written_by'] ?? null),
            $text($row['submitted_by'] ?? null),
            Timestamps::read($row['submitted_at'] ?? null),
            $text($row['approved_by'] ?? null),
            Timestamps::read($row['approved_at'] ?? null),
            Values::str($row['review_hash'] ?? null),
            is_numeric($version) ? (int) $version : 0,
        );
    }

    /**
     * Whether the review, or the reply it carries, is other than it was when this reply was written.
     */
    public function isStale(ReplyDraft $draft, StoredReview $review): bool
    {
        return $draft->reviewHash !== $this->hash($review);
    }

    /**
     * Write or edit the reply, which returns it to draft. Text saved unchanged changes nothing.
     */
    public function save(StoredReview $review, string $comment, int $version, string $by): ?string
    {
        if (trim($comment) === '') {
            return 'The reply has no text.';
        }

        if (strlen($comment) > ReviewReplies::MAX_BYTES) {
            return sprintf('The reply is %d bytes, over the %d-byte limit Google sets.', strlen($comment), ReviewReplies::MAX_BYTES);
        }

        return $this->changing($review, fn (): ?string => $this->write($review, $comment, $version, $by));
    }

    private function write(StoredReview $review, string $comment, int $version, string $by): ?string
    {
        $held = $this->find($review->location, $review->reviewId);
        $open = $held instanceof ReplyDraft && $held->state !== ReplyState::Posted ? $held : null;

        // Zero says the person was shown no unsent reply
        if (($open->version ?? 0) !== $version) {
            return self::CHANGED;
        }

        // A reply still on the review is what the next one is edited from, so its writers stay its writers
        $carried = $open ?? ($held instanceof ReplyDraft && $held->comment === $review->replyComment ? $held : null);

        if ($open instanceof ReplyDraft && $open->comment === $comment && ! $this->isStale($open, $review)) {
            return null;
        }

        // The step and its audit row are written together, or neither is
        new ReplyDraftRecord()->getConnection()->transaction(function () use ($review, $comment, $by, $held, $carried): void {
            $this->store($review, $comment, $by, $held, $carried);
            $this->withdrawRequest($review);
            // A sent reply no longer on the review was deleted, so this draft follows the deletion
            $from = $held?->state === ReplyState::Posted && $review->replyComment === null ? ReplyHistory::DELETED : $held?->state->value;
            new ReplyHistory()->record($review->location, $review->reviewId, $comment, $from, ReplyState::Draft->value, $by, ($held->version ?? 0) + 1);
        });

        return null;
    }

    private function store(StoredReview $review, string $comment, string $by, ?ReplyDraft $held, ?ReplyDraft $carried): void
    {
        ReplyDraftRecord::query()->updateOrCreate(['location' => $review->location, 'review_id' => $review->reviewId], [
            'comment' => $comment,
            'state' => ReplyState::Draft->value,
            'authors' => json_encode(array_values(array_unique([...($carried->authors ?? []), $by])), JSON_THROW_ON_ERROR),
            'written_by' => $by,
            'submitted_by' => null,
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
            'review_hash' => $this->hash($review),
            'version' => ($held->version ?? 0) + 1,
        ]);
    }

    /**
     * Ask for approval of a draft.
     */
    public function submit(StoredReview $review, int $version, string $by, DateTimeImmutable $at): ?string
    {
        return $this->changing($review, fn (): ?string => $this->ask($review, $version, $by, $at));
    }

    private function ask(StoredReview $review, int $version, string $by, DateTimeImmutable $at): ?string
    {
        $draft = $this->find($review->location, $review->reviewId);

        if ($draft instanceof ReplyDraft && $this->isStale($draft, $review)) {
            return self::REVIEW_CHANGED;
        }

        // Nobody is asked to approve text that could not be sent
        $unfilled = $draft instanceof ReplyDraft ? ReplyTemplates::unfilled($draft->comment) : null;

        if ($unfilled !== null) {
            return $unfilled;
        }

        return $this->move($review, $version, [ReplyState::Draft], ReplyState::Submitted, $by, ['submitted_by' => $by, 'submitted_at' => Timestamps::column($at)]);
    }

    /**
     * Approve a submitted reply, which nobody who wrote any of it may do.
     */
    public function approve(StoredReview $review, int $version, string $by, DateTimeImmutable $at): ?string
    {
        return $this->changing($review, fn (): ?string => $this->grant($review, $version, $by, $at));
    }

    private function grant(StoredReview $review, int $version, string $by, DateTimeImmutable $at): ?string
    {
        $draft = $this->find($review->location, $review->reviewId);

        if ($draft instanceof ReplyDraft) {
            if (in_array($by, $draft->authors, true)) {
                return 'You wrote this reply, so someone else has to approve it.';
            }

            if ($this->isStale($draft, $review)) {
                return self::REVIEW_CHANGED;
            }
        }

        return $this->move($review, $version, [ReplyState::Submitted], ReplyState::Approved, $by, ['approved_by' => $by, 'approved_at' => Timestamps::column($at)]);
    }

    /**
     * Return a submitted or approved reply to draft.
     */
    public function reject(StoredReview $review, int $version, string $by): ?string
    {
        return $this->changing($review, fn (): ?string => $this->move($review, $version, [ReplyState::Submitted, ReplyState::Approved], ReplyState::Draft, $by, [
            'submitted_by' => null,
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
        ]));
    }

    /**
     * Why this text may not be sent to Google for this review, or null where it is the approved reply.
     *
     * @param  ?int  $version  The version the send was asked for, where it names one.
     */
    public function unapproved(?StoredReview $review, string $comment, ?int $version = null): ?string
    {
        $unapproved = 'Replies need approval before they are sent, and this one is not approved.';

        if (! $review instanceof StoredReview) {
            return $unapproved;
        }

        $draft = $this->find($review->location, $review->reviewId);

        if (! $draft instanceof ReplyDraft || $draft->state !== ReplyState::Approved || $draft->comment !== $comment || ($version !== null && $draft->version !== $version)) {
            return $unapproved;
        }

        return $this->isStale($draft, $review) ? self::REVIEW_CHANGED : null;
    }

    /**
     * Record that Google took the approved reply. A reply edited while it was being sent stays as it is.
     */
    public function posted(string $location, string $reviewId, string $comment): void
    {
        $this->sent($location, $reviewId, $comment, ReplyState::Posted);
    }

    /**
     * Return a reply Google took and then rejected to draft, so it can be rewritten and approved again.
     */
    public function returned(string $location, string $reviewId, string $comment): void
    {
        $this->sent($location, $reviewId, $comment, ReplyState::Draft);
    }

    /**
     * @param  Closure(): ?string  $change
     */
    private function changing(StoredReview $review, Closure $change): ?string
    {
        try {
            return $this->exclusive($review->location, $review->reviewId, $change);
        } catch (LockTimeoutException) {
            return self::BUSY;
        }
    }

    private function sent(string $location, string $reviewId, string $comment, ReplyState $to): void
    {
        $draft = $this->find($location, $reviewId);

        if (! $draft instanceof ReplyDraft || $draft->comment !== $comment) {
            return;
        }

        ReplyDraftRecord::query()
            ->where(['location' => $location, 'review_id' => $reviewId, 'version' => $draft->version, 'state' => ReplyState::Approved->value])
            ->update(['state' => $to->value, 'version' => $draft->version + 1]);
    }

    /**
     * @param  non-empty-list<ReplyState>  $from
     * @param  array<string, ?string>  $with
     */
    private function move(StoredReview $review, int $version, array $from, ReplyState $to, string $by, array $with): ?string
    {
        return new ReplyDraftRecord()->getConnection()->transaction(fn (): ?string => $this->step($review, $version, $from, $to, $by, $with));
    }

    /**
     * @param  non-empty-list<ReplyState>  $from
     * @param  array<string, ?string>  $with
     */
    private function step(StoredReview $review, int $version, array $from, ReplyState $to, string $by, array $with): ?string
    {
        $held = $this->find($review->location, $review->reviewId);

        // One statement, so of two changes made to the same version only the first is taken
        $moved = ReplyDraftRecord::query()
            ->where(['location' => $review->location, 'review_id' => $review->reviewId, 'version' => $version])
            ->whereIn('state', $from)
            ->update([...$with, 'state' => $to->value, 'version' => $version + 1]);

        // A version that moved was held, so the second test only says so to the reader and the analyzer
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($moved !== 1 || ! $held instanceof ReplyDraft) {
            return self::CHANGED;
        }

        // A request to approve is about the reply as it stood before this step
        $this->withdrawRequest($review);

        // Sending a reply back is its own step, told apart from someone saving new text
        new ReplyHistory()->record($review->location, $review->reviewId, $held->comment, $held->state->value, $to === ReplyState::Draft ? ReplyHistory::RETURNED : $to->value, $by, $version + 1);

        return null;
    }

    /**
     * Drop the request that a particular person approve this reply.
     */
    private function withdrawRequest(StoredReview $review): void
    {
        if (ReviewAssignmentRecord::kept()) {
            ReviewAssignmentRecord::query()->where(['location' => $review->location, 'review_id' => $review->reviewId])->update(['approver' => null]);
        }
    }

    private function hash(StoredReview $review): string
    {
        // The reply on the review is part of it: one posted or removed since makes an approval out of date
        return hash('sha256', json_encode([$review->rating, $review->comment, $review->replyComment], JSON_THROW_ON_ERROR));
    }
}
