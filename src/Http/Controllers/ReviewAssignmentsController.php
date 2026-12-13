<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyDraft;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewAssignments;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

/**
 * Assigning a review, or its reply's approval, from the reviews page. Who may assign and who may be
 * assigned are both checked here, whatever the page offered.
 */
final class ReviewAssignmentsController extends CpController
{
    public function assignee(Request $request, ReviewStore $store, ReviewPolicy $policy, ReviewAssignments $assignments): RedirectResponse
    {
        [$by, $review] = $this->assigning($request, $store, $policy);
        $to = Values::str($request->input('user'));
        // Nobody is named by an empty id, so none is chosen for one
        $chosen = $assignments->answerers($this->named($to), $review)[0] ?? null;

        if ($to !== '' && ! $chosen instanceof StatamicUser) {
            return back()->withErrors(['assignment' => 'That person cannot reply to this review, so it cannot be assigned to them.']);
        }

        // The id the account holds, not the text that was sent
        $assignments->assign($review, $chosen === null ? null : Values::str($chosen->getAuthIdentifier()), $by, DateTimeImmutable::createFromInterface(Date::now()));
        Toast::success($to === '' ? 'Review returned to the shared queue.' : 'Review assigned.');

        return back();
    }

    public function approver(Request $request, ReviewStore $store, ReviewPolicy $policy, ReviewAssignments $assignments, ReplyApproval $approval): RedirectResponse
    {
        abort_unless($approval->required(), 404);
        [$by, $review] = $this->assigning($request, $store, $policy);
        $to = Values::str($request->input('user'));

        // Held against the reply's own changes, so the request cannot outlive the text it was about
        return $approval->exclusive($review->location, $review->reviewId, function () use ($assignments, $approval, $review, $to, $by): RedirectResponse {
            $draft = $approval->find($review->location, $review->reviewId);
            $chosen = $draft instanceof ReplyDraft ? $assignments->approvers($this->named($to), $review, $draft)[0] ?? null : null;

            if ($to !== '' && ! $chosen instanceof StatamicUser) {
                return back()->withErrors(['assignment' => 'That person cannot approve this reply. Choose someone who may approve it and wrote none of it.']);
            }

            $assignments->assignApprover($review, $chosen === null ? null : Values::str($chosen->getAuthIdentifier()), $by, DateTimeImmutable::createFromInterface(Date::now()));
            Toast::success($to === '' ? 'Approval returned to the shared queue.' : 'Approval assigned.');

            return back();
        });
    }

    /**
     * The user with this id, as a list to judge, empty where there is none.
     *
     * @return list<StatamicUser>
     */
    private function named(string $id): array
    {
        $user = User::find($id);

        return $user instanceof StatamicUser ? [$user] : [];
    }

    /**
     * The id of the user assigning, and the review, where they may assign it.
     *
     * @return array{string, StoredReview}
     */
    private function assigning(Request $request, ReviewStore $store, ReviewPolicy $policy): array
    {
        $user = User::current();
        $review = $store->find(Values::str($request->input('location')), Values::str($request->input('review')));

        // Not told apart from a review outside the user's scope
        abort_if(! $user instanceof StatamicUser || ! $review instanceof StoredReview, 403);
        $policy->assign($user, $review)->authorize();

        return [Values::str($user->getAuthIdentifier()), $review];
    }
}
