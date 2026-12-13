<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ListingAccounts;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyGuardrail;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyResult;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewFilters;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewList;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * The reviews page: the reviews a user may see, and what that user may do with each.
 *
 * Every action asks `ReviewPolicy` about the review it names, so a review outside the user's scope, one
 * that is not stored, and a missing permission are all refused alike.
 */
final class ReviewsController extends CpController
{
    public function index(Request $request, ReviewList $reviews, Access $access, ReplyGuardrail $guardrail): Response
    {
        $user = $this->user();
        $filters = ReviewFilters::fromRequest($request);
        $unconfigured = $access->isUnconfigured($user);
        $may = static fn (string $permission): bool => $user->isSuper() || $user->hasPermission($permission) === true;

        return Inertia::render('listings-management::Reviews', [
            'unconfigured' => $unconfigured,
            'list' => $unconfigured ? null : $reviews->page($user, $filters, (int) Values::str($request->query('page'))),
            'options' => $unconfigured ? null : $reviews->options($user),
            'filters' => $filters->toArray(),
            'can' => [
                'reply' => $may('create review replies') && $may('send review replies'),
                'acknowledge' => $may('acknowledge reviews'),
                'flag' => $may('flag reviews as needing a reply'),
            ],
            'guardrail' => ['warning' => $guardrail->warning(), 'checklist' => $guardrail->checklist()],
            'maxBytes' => ReviewReplies::MAX_BYTES,
            'url' => cp_route('listings-management.reviews'),
            'replyUrl' => cp_route('listings-management.reviews.reply'),
            'deleteUrl' => cp_route('listings-management.reviews.delete-reply'),
            'acknowledgeUrl' => cp_route('listings-management.reviews.acknowledge'),
            'flagUrl' => cp_route('listings-management.reviews.flag'),
        ]);
    }

    public function reply(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyGuardrail $guardrail, ListingAccounts $accounts, ReviewReplies $replies): RedirectResponse
    {
        $user = $this->user();
        $review = $this->review($request, $store);
        $policy->replyDirectly($user, $review)->authorize();

        if (! $guardrail->isComplete($request->input('checklist'))) {
            throw ValidationException::withMessages(['checklist' => 'Confirm every statement in the checklist before sending.']);
        }

        $comment = Values::str($request->input('comment'));
        $name = $this->name($review, $accounts);
        $by = Values::str($user->getAuthIdentifier());

        $guardrail->record($review, $by, $comment, $this->now());

        return $this->answer($replies->post($name, $comment, by: $by));
    }

    public function deleteReply(Request $request, ReviewStore $store, ReviewPolicy $policy, ListingAccounts $accounts, ReviewReplies $replies): RedirectResponse
    {
        $user = $this->user();
        $review = $this->review($request, $store);
        $policy->replyDirectly($user, $review)->authorize();

        return $this->answer($replies->delete($this->name($review, $accounts), by: Values::str($user->getAuthIdentifier())));
    }

    public function acknowledge(Request $request, ReviewStore $store, ReviewPolicy $policy): RedirectResponse
    {
        $user = $this->user();
        $review = $this->review($request, $store);
        $policy->acknowledge($user, $review)->authorize();

        $store->saveState($review->location, $review->reviewId, $store->state($review->location, $review->reviewId)->acknowledge(Values::str($user->getAuthIdentifier()), $this->now()));
        Toast::success('Review marked as acknowledged.');

        return back();
    }

    public function flag(Request $request, ReviewStore $store, ReviewPolicy $policy): RedirectResponse
    {
        $user = $this->user();
        $review = $this->review($request, $store);
        $policy->flag($user, $review)->authorize();

        $request->validate(['needs_reply' => ['required', 'boolean']]);
        $needsReply = $request->boolean('needs_reply');

        $store->saveState($review->location, $review->reviewId, $store->state($review->location, $review->reviewId)->flag($needsReply, Values::str($user->getAuthIdentifier()), $this->now()));
        Toast::success($needsReply ? 'Review flagged as needing a reply.' : 'Review marked as not needing a reply.');

        return back();
    }

    private function user(): StatamicUser
    {
        $user = User::current();

        // The route's permission lets a person in; with no user to scope to, nothing is shown
        abort_if($user === null, 403);

        return $user;
    }

    private function review(Request $request, ReviewStore $store): StoredReview
    {
        $review = $store->find(Values::str($request->input('location')), Values::str($request->input('review')));

        // Not told apart from a review outside the user's scope
        abort_if(! $review instanceof StoredReview, 403);

        return $review;
    }

    private function name(StoredReview $review, ListingAccounts $accounts): string
    {
        $account = $accounts->of($review->location);

        if ($account === null) {
            throw ValidationException::withMessages(['reply' => 'The Google account of this listing is not known yet. Try again after the next review sweep.']);
        }

        return $account.'/'.$review->location.'/reviews/'.$review->reviewId;
    }

    private function answer(ReplyResult $result): RedirectResponse
    {
        // Google takes a reply it then rejects, which is no success for the person who sent it
        if (! $result->status->changed() || $result->status === ReplyStatus::Rejected) {
            return back()->withErrors(['reply' => $result->message]);
        }

        Toast::success($result->message);

        return back();
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface(Date::now());
    }
}
