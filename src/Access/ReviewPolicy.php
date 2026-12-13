<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Access;

use Illuminate\Auth\Access\Response;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * What a user may do with reviews: the permission for the action, `view reviews`
 * with it, and the review's listing in the user's scope.
 *
 * Every page and request that shows or changes a review asks here, through
 * Laravel's gate: `Gate::authorize('sendReply', $review)`. The entries judged are
 * those of the latest stored version, whichever version is passed in.
 */
final readonly class ReviewPolicy
{
    /** What the abilities another person can be assigned for take. */
    private const array TAKES = [
        'draftReply' => ['view reviews', 'create review replies'],
        'replyDirectly' => ['view reviews', 'create review replies', 'send review replies'],
        'approveReply' => ['view reviews', 'approve review replies'],
    ];

    public function __construct(private Access $access, private ReviewStore $reviews) {}

    /**
     * See reviews at all: the pages, the list and the counts.
     */
    public function viewAny(mixed $user): Response
    {
        return $this->decide($user, ['view reviews']);
    }

    /**
     * Edit the reply templates, which belong to no listing.
     */
    public function manageTemplates(mixed $user): Response
    {
        return $this->decide($user, ['view reviews', 'manage review reply templates']);
    }

    /**
     * See one review.
     */
    public function view(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, ['view reviews'], $review);
    }

    /**
     * Write or edit a draft reply.
     */
    public function draftReply(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, self::TAKES['draftReply'], $review);
    }

    /**
     * Approve a submitted reply.
     */
    public function approveReply(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, self::TAKES['approveReply'], $review);
    }

    /**
     * Send an approved reply to Google.
     */
    public function sendReply(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, ['view reviews', 'send review replies'], $review);
    }

    /**
     * Write a reply and send it in one step, with no approval in between.
     */
    public function replyDirectly(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, self::TAKES['replyDirectly'], $review);
    }

    /**
     * Assign a review, or its reply's approval, to someone.
     */
    public function assign(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, ['view reviews', 'assign reviews'], $review);
    }

    /**
     * Mark a review as looked at.
     */
    public function acknowledge(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, ['view reviews', 'acknowledge reviews'], $review);
    }

    /**
     * Mark a review as needing a reply, or clear the mark.
     */
    public function flag(mixed $user, StoredReview $review): Response
    {
        return $this->decide($user, ['view reviews', 'flag reviews as needing a reply'], $review);
    }

    /**
     * Those of these users who have one ability on a review. The review is read once for all of them.
     *
     * @param  'draftReply'|'replyDirectly'|'approveReply'  $ability
     * @param  array<array-key, StatamicUser>  $users
     * @return list<StatamicUser>
     */
    public function among(string $ability, array $users, StoredReview $review): array
    {
        $latest = $this->reviews->find($review->location, $review->reviewId);

        if (! $latest instanceof StoredReview) {
            return [];
        }

        return array_values(array_filter($users, fn (StatamicUser $user): bool => $this->holds($user, self::TAKES[$ability])->allowed() && $this->covers($user, $latest)));
    }

    /**
     * @param  mixed  $user  The signed-in user, as Laravel's gate holds it.
     * @param  list<string>  $permissions  Every permission the action takes.
     * @param  ?StoredReview  $review  The review acted on, or null for reviews as a whole.
     */
    private function decide(mixed $user, array $permissions, ?StoredReview $review = null): Response
    {
        $user = User::fromUser($user);

        if (! $user instanceof StatamicUser) {
            return Response::deny();
        }

        $held = $this->holds($user, $permissions);

        if ($held->denied() || ! $review instanceof StoredReview) {
            return $held;
        }

        // The copy in hand may be an earlier version, or one deleted since it was read
        $latest = $this->reviews->find($review->location, $review->reviewId);

        if (! $latest instanceof StoredReview || ! $this->covers($user, $latest)) {
            return Response::deny();
        }

        return Response::allow();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function holds(StatamicUser $user, array $permissions): Response
    {
        if (! $user->isSuper() && ! array_all($permissions, static fn (string $permission): bool => $user->hasPermission($permission) === true)) {
            return Response::deny();
        }

        return $this->access->isUnconfigured($user) ? Response::deny(Access::UNCONFIGURED) : Response::allow();
    }

    private function covers(StatamicUser $user, StoredReview $latest): bool
    {
        return $this->access->covers($user, $latest->locationEntryId, $latest->providerEntryId);
    }
}
