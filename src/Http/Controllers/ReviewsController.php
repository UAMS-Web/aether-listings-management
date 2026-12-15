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
use Statamic\Auth\User as AuthUser;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ListingAccounts;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyApproval;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyDraft;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyGuardrail;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyHistory;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyResult;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyState;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyStatus;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyTemplates;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ClosedReviewHistory;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewAssignments;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewFilters;
use UAMSWeb\Aether\People\ListingsManagement\Reviews\ReviewList;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;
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
    public function index(Request $request, ReviewList $reviews, Access $access, ReplyGuardrail $guardrail, ReplyApproval $approval, ReviewStore $store, ReplyTemplates $templates, ReviewPolicy $policy, ReplyHistory $history, ReviewAssignments $assignments): Response
    {
        $user = $this->user();
        $filters = ReviewFilters::fromRequest($request);
        $unconfigured = $access->isUnconfigured($user);
        $may = static fn (string $permission): bool => $user->isSuper() || $user->hasPermission($permission) === true;

        $list = $unconfigured ? null : $reviews->page($user, $filters, (int) Values::str($request->query('page')));
        $gated = $approval->required();

        // A row listed is a review this user may see, so its history is theirs to read
        if ($list !== null) {
            $list['rows'] = array_map(fn (array $row): array => $this->withHistory($row, $history), $list['rows']);
        }

        // An unsent reply is shown to those who work on replies, not to everyone who reads reviews
        if ($list !== null && $gated && ($may('create review replies') || $may('approve review replies') || $may('send review replies'))) {
            $list['rows'] = array_map(fn (array $row): array => [...$row, 'draft' => $this->draft($row, $user, $approval, $store)], $list['rows']);
        }

        // A site that has not migrated for assignments shows none, and offers none
        $assignable = $list !== null && ReviewAssignmentRecord::kept();

        if ($assignable) {
            $list['rows'] = $this->withAssignments($list['rows'], $user, $policy, $assignments, $approval, $store);
        }

        return Inertia::render('listings-management::Reviews', [
            'assignable' => $assignable,
            'me' => Values::str($user->getAuthIdentifier()),
            'assignUrl' => cp_route('listings-management.reviews.assign'),
            'assignApproverUrl' => cp_route('listings-management.reviews.assign-approver'),
            'unconfigured' => $unconfigured,
            'list' => $list,
            'options' => $unconfigured ? null : $reviews->options($user),
            'filters' => $filters->toArray(),
            'can' => [
                'reply' => $may('create review replies') && $may('send review replies'),
                'acknowledge' => $may('acknowledge reviews'),
                'flag' => $may('flag reviews as needing a reply'),
                // The steps of the approval path, which are not there with approval off
                ...($gated ? ['draft' => $may('create review replies'), 'approve' => $may('approve review replies'), 'send' => $may('send review replies')] : []),
            ],
            'guardrail' => ['warning' => $guardrail->warning(), 'checklist' => $guardrail->checklist()],
            'maxBytes' => ReviewReplies::MAX_BYTES,
            // Offered to those who write replies; changing them is its own page and permission
            'templates' => $may('create review replies') ? $templates->all() : [],
            'templatesUrl' => $policy->manageTemplates($user)->allowed() ? cp_route('listings-management.reviews.templates') : null,
            'url' => cp_route('listings-management.reviews'),
            'replyUrl' => cp_route('listings-management.reviews.reply'),
            'deleteUrl' => cp_route('listings-management.reviews.delete-reply'),
            'acknowledgeUrl' => cp_route('listings-management.reviews.acknowledge'),
            'flagUrl' => cp_route('listings-management.reviews.flag'),
            'approval' => $gated,
            'draftUrl' => cp_route('listings-management.reviews.draft'),
            'submitUrl' => cp_route('listings-management.reviews.submit'),
            'approveUrl' => cp_route('listings-management.reviews.approve'),
            'rejectUrl' => cp_route('listings-management.reviews.reject'),
            'sendUrl' => cp_route('listings-management.reviews.send'),
            'historyUrl' => cp_route('listings-management.reviews.history'),
        ]);
    }

    /**
     * The reply history of reviews no longer stored, for those who could see the review now. It shows the
     * steps only: the review, its reviewer and its earlier versions are not kept to show.
     */
    public function history(Request $request, ClosedReviewHistory $history, Access $access): Response
    {
        $user = $this->user();
        $unconfigured = $access->isUnconfigured($user);
        $list = $unconfigured ? null : $history->page($user, (int) Values::str($request->query('page')));

        if ($list !== null) {
            $list['rows'] = array_map(fn (array $row): array => [...$row, 'steps' => $this->named($row['steps'])], $list['rows']);
        }

        return Inertia::render('listings-management::ReviewHistory', [
            'unconfigured' => $unconfigured,
            'list' => $list,
            'url' => cp_route('listings-management.reviews.history'),
            'reviewsUrl' => cp_route('listings-management.reviews'),
        ]);
    }

    public function reply(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyGuardrail $guardrail, ListingAccounts $accounts, ReviewReplies $replies): RedirectResponse
    {
        $user = $this->user();
        $review = $this->review($request, $store);
        $policy->replyDirectly($user, $review)->authorize();

        // With approval on there is no sending a reply in one step
        abort_if(new ReplyApproval()->required(), 403);
        $this->confirmed($request, $guardrail);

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

    public function saveDraft(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyApproval $approval): RedirectResponse
    {
        [$user, $review] = $this->onApprovalPath($request, $store, $approval);
        $policy->draftReply($user, $review)->authorize();

        return $this->moved($approval->save($review, Values::str($request->input('comment')), $request->integer('version'), Values::str($user->getAuthIdentifier())), 'Draft saved.');
    }

    public function submitDraft(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyGuardrail $guardrail, ReplyApproval $approval): RedirectResponse
    {
        [$user, $review] = $this->onApprovalPath($request, $store, $approval);
        $policy->draftReply($user, $review)->authorize();
        $this->confirmed($request, $guardrail);

        $by = Values::str($user->getAuthIdentifier());
        // Read before the step, so what is recorded is the text of the version the person confirmed
        $shown = $approval->find($review->location, $review->reviewId);
        $why = $approval->submit($review, $request->integer('version'), $by, $this->now());

        return $this->acknowledged($why, $review, $by, $shown, $guardrail, 'Reply submitted for approval.');
    }

    public function approveDraft(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyGuardrail $guardrail, ReplyApproval $approval): RedirectResponse
    {
        [$user, $review] = $this->onApprovalPath($request, $store, $approval);
        $policy->approveReply($user, $review)->authorize();
        $this->confirmed($request, $guardrail);

        $by = Values::str($user->getAuthIdentifier());
        $shown = $approval->find($review->location, $review->reviewId);
        $why = $approval->approve($review, $request->integer('version'), $by, $this->now());

        return $this->acknowledged($why, $review, $by, $shown, $guardrail, 'Reply approved.');
    }

    public function rejectDraft(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyApproval $approval): RedirectResponse
    {
        [$user, $review] = $this->onApprovalPath($request, $store, $approval);
        $policy->approveReply($user, $review)->authorize();

        return $this->moved($approval->reject($review, $request->integer('version'), Values::str($user->getAuthIdentifier())), 'Reply returned to draft.');
    }

    public function sendDraft(Request $request, ReviewStore $store, ReviewPolicy $policy, ReplyGuardrail $guardrail, ReplyApproval $approval, ListingAccounts $accounts, ReviewReplies $replies): RedirectResponse
    {
        [$user, $review] = $this->onApprovalPath($request, $store, $approval);
        $policy->sendReply($user, $review)->authorize();
        $this->confirmed($request, $guardrail);

        $draft = $approval->find($review->location, $review->reviewId);

        // The text sent is the one held as approved, never one that came with the request
        if (! $draft instanceof ReplyDraft || $draft->version !== $request->integer('version') || $draft->state !== ReplyState::Approved) {
            return back()->withErrors(['reply' => ReplyApproval::CHANGED]);
        }

        $name = $this->name($review, $accounts);
        $by = Values::str($user->getAuthIdentifier());

        $guardrail->record($review, $by, $draft->comment, $this->now());

        return $this->answer($replies->post($name, $draft->comment, by: $by, version: $draft->version));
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

    /**
     * The user and the review of a step on the approval path, which is not there with approval off.
     *
     * @return array{StatamicUser, StoredReview}
     */
    private function onApprovalPath(Request $request, ReviewStore $store, ReplyApproval $approval): array
    {
        $user = $this->user();

        abort_unless($approval->required(), 404);

        return [$user, $this->review($request, $store)];
    }

    private function confirmed(Request $request, ReplyGuardrail $guardrail): void
    {
        if (! $guardrail->isComplete($request->input('checklist'))) {
            throw ValidationException::withMessages(['checklist' => 'Confirm every statement in the checklist before sending.']);
        }
    }

    /**
     * Answer a step that took a confirmed checklist, recording the confirmation where the step was taken.
     */
    private function acknowledged(?string $why, StoredReview $review, string $by, ?ReplyDraft $shown, ReplyGuardrail $guardrail, string $done): RedirectResponse
    {
        // A step is only taken on a reply that was there to be read, so no step succeeds without one
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($why === null && $shown instanceof ReplyDraft) {
            $guardrail->record($review, $by, $shown->comment, $this->now());
        }

        return $this->moved($why, $done);
    }

    private function moved(?string $why, string $done): RedirectResponse
    {
        if ($why !== null) {
            return back()->withErrors(['reply' => $why]);
        }

        Toast::success($done);

        return back();
    }

    /**
     * The unsent reply of a listed review as the page shows it, or null where there is none.
     *
     * @param  array<string, mixed>  $row
     * @return ?array<string, mixed>
     */
    private function draft(array $row, StatamicUser $user, ReplyApproval $approval, ReviewStore $store): ?array
    {
        $location = Values::str($row['location'] ?? null);
        $id = Values::str($row['reviewId'] ?? null);
        $draft = $approval->find($location, $id);
        $review = $store->find($location, $id);

        if (! $draft instanceof ReplyDraft || $draft->state === ReplyState::Posted) {
            return null;
        }

        $name = $this->userName(...);

        return [
            'state' => $draft->state->value,
            'comment' => $draft->comment,
            'version' => $draft->version,
            'writtenBy' => $name($draft->writtenBy),
            'submittedBy' => $name($draft->submittedBy),
            'submittedAt' => $draft->submittedAt?->format('Y-m-d'),
            'approvedBy' => $name($draft->approvedBy),
            'mine' => in_array(Values::str($user->getAuthIdentifier()), $draft->authors, true),
            // A listed row is a stored review, so there is none only where a purge ran during the request
            // @pest-mutate-ignore: InstanceOfToTrue
            'stale' => ! $review instanceof StoredReview || $approval->isStale($draft, $review),
        ];
    }

    /**
     * The listed rows with who they are assigned to, and for those the user may assign, to whom.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withAssignments(array $rows, StatamicUser $user, ReviewPolicy $policy, ReviewAssignments $assignments, ReplyApproval $approval, ReviewStore $store): array
    {
        $gated = $approval->required();
        $holds = static fn (string $permission): bool => $user->isSuper() || $user->hasPermission($permission) === true;
        $may = $holds('assign reviews');
        // Who is asked to approve says a reply is waiting, which a reader is not told
        $seesApprover = $gated && ($may || $holds('create review replies') || $holds('approve review replies') || $holds('send review replies'));
        // Read once for the page, not once a row
        $everyone = [];

        foreach ($may ? User::all() : [] as $one) {
            // Statamic keeps only its own users; the collection's type does not say so
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($one instanceof StatamicUser) {
                $everyone[] = $one;
            }
        }

        $choice = fn (StatamicUser $one): array => ['value' => Values::str($one->getAuthIdentifier()), 'label' => $this->label($one)];

        return array_map(function (array $row) use ($user, $policy, $assignments, $approval, $store, $gated, $may, $seesApprover, $everyone, $choice): array {
            $location = Values::str($row['location'] ?? null);
            $id = Values::str($row['reviewId'] ?? null);
            $held = $assignments->of($location, $id);
            $row['assignment'] = [
                'assignee' => $this->userName($held['assignee']),
                'assigneeId' => $held['assignee'],
                'approver' => $seesApprover ? $this->userName($held['approver']) : null,
                'approverId' => $seesApprover ? $held['approver'] : null,
            ];
            $review = $may ? $store->find($location, $id) : null;

            if (! $review instanceof StoredReview || ! $policy->assign($user, $review)->allowed()) {
                return $row;
            }

            $row['assignment']['assignees'] = array_map($choice, $assignments->answerers($everyone, $review));
            $draft = $gated ? $approval->find($location, $id) : null;

            if ($draft instanceof ReplyDraft && $draft->state === ReplyState::Submitted) {
                $row['assignment']['approvers'] = array_map($choice, $assignments->approvers($everyone, $review, $draft));
            }

            return $row;
        }, $rows);
    }

    /**
     * A listed row with the steps its reply has taken, where it has taken any.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withHistory(array $row, ReplyHistory $history): array
    {
        $steps = $history->of(Values::str($row['location'] ?? null), Values::str($row['reviewId'] ?? null));

        return $steps === [] ? $row : [...$row, 'history' => $this->named($steps)];
    }

    /**
     * History steps as a page shows them: the user named and the time to the minute.
     *
     * @param  list<array{comment: ?string, from: ?string, to: string, by: ?string, at: string, version: ?int}>  $steps
     * @return list<array{comment: ?string, from: ?string, to: string, by: ?string, at: string, version: ?int}>
     */
    private function named(array $steps): array
    {
        return array_map(fn (array $step): array => [...$step, 'by' => $this->userName($step['by']), 'at' => substr($step['at'], 0, 16)], $steps);
    }

    private function userName(?string $id): ?string
    {
        $found = $id === null ? null : User::find($id);

        // A user who is gone, or one of another kind, is named by id
        return $found instanceof AuthUser ? $this->label($found) : $id;
    }

    /**
     * A user's name, or their address or id where they have none.
     */
    private function label(StatamicUser $user): string
    {
        // Every user Statamic keeps is one of its own, which has a name; the contract does not say so
        // @pest-mutate-ignore: InstanceOfToTrue, EmptyStringToNotEmpty
        return ($user instanceof AuthUser ? Values::str($user->name()) : '') ?: (Values::str($user->email()) ?: Values::str($user->getAuthIdentifier()));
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
