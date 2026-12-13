<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Reviews;

use DateTimeImmutable;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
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
     * Whether the table is there, which it is not until the site has migrated.
     */
    public function kept(): bool
    {
        $record = new ReviewAssignmentRecord;

        return $record->getConnection()->getSchemaBuilder()->hasTable($record->getTable());
    }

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
     * The users who hold what answering or approving takes, before anyone's scope is asked.
     *
     * @return list<StatamicUser>
     */
    public function holders(string $permission): array
    {
        $holders = [];

        foreach (User::all() as $user) {
            if ($user instanceof StatamicUser && ($user->isSuper() || $user->hasPermission($permission) === true)) {
                $holders[] = $user;
            }
        }

        return $holders;
    }

    /**
     * Whether a review may be assigned to this user to answer.
     */
    public function mayAnswer(?StatamicUser $user, StoredReview $review): bool
    {
        return $this->policy->draftReply($user, $review)->allowed();
    }

    /**
     * Whether this user may be asked to approve the reply: one who may approve it and wrote none of it.
     */
    public function mayApprove(?StatamicUser $user, StoredReview $review, ReplyDraft $draft): bool
    {
        return $draft->state === ReplyState::Submitted
            && $this->policy->approveReply($user, $review)->allowed()
            && ! in_array(Values::str($user?->getAuthIdentifier()), $draft->authors, true);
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
