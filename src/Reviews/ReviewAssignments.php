<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Reviews;

use DateTimeImmutable;
use Statamic\Contracts\Auth\User as StatamicUser;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyDraft;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyState;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * Work assigned on top of the shared queues: who is to answer a review, and who is asked to approve
 * its reply. An assignment grants nothing: what a person sees and may do is still `ReviewPolicy`'s
 * to say, and every queue stays open to whoever else is eligible.
 */
final readonly class ReviewAssignments
{
    public function __construct(private ReviewPolicy $policy) {}

    /**
     * The ids of the people a review is assigned to.
     *
     * @return array{assignee: ?string, approver: ?string}
     */
    public function of(string $location, string $reviewId): array
    {
        $record = ReviewAssignmentRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->first();
        $id = static fn (string $key): ?string => Values::str($record?->getAttribute($key)) ?: null;

        return ['assignee' => $id('assignee'), 'approver' => $id('approver')];
    }

    /**
     * Those of these users a review may be assigned to: whoever can reply to it.
     *
     * @param  list<StatamicUser>  $users
     * @return list<StatamicUser>
     */
    public function answerers(array $users, StoredReview $review): array
    {
        // With approval off there is no draft to write, only a reply to send
        return $this->policy->among(new ReplyApproval()->required() ? 'draftReply' : 'replyDirectly', $users, $review);
    }

    /**
     * Those of these users who may be asked to approve the reply: they may approve it and wrote none of it.
     *
     * @param  list<StatamicUser>  $users
     * @return list<StatamicUser>
     */
    public function approvers(array $users, StoredReview $review, ReplyDraft $draft): array
    {
        if ($draft->state !== ReplyState::Submitted) {
            return [];
        }

        return $this->policy->among('approveReply', array_values(array_filter($users, static fn (StatamicUser $user): bool => ! in_array(Values::str($user->getAuthIdentifier()), $draft->authors, true))), $review);
    }

    /**
     * Assign a review, or with null return it to the shared queue.
     */
    public function assign(StoredReview $review, ?string $to, string $by, DateTimeImmutable $at): void
    {
        $this->set($review, 'assignee', $to, $by, $at);
    }

    /**
     * Ask a person to approve a review's reply, or with null ask nobody in particular.
     */
    public function assignApprover(StoredReview $review, ?string $to, string $by, DateTimeImmutable $at): void
    {
        $this->set($review, 'approver', $to, $by, $at);
    }

    private function set(StoredReview $review, string $column, ?string $to, string $by, DateTimeImmutable $at): void
    {
        ReviewAssignmentRecord::query()->updateOrCreate(
            ['location' => $review->location, 'review_id' => $review->reviewId],
            [$column => $to, 'assigned_by' => $by, 'assigned_at' => Timestamps::column($at)],
        );
    }
}
