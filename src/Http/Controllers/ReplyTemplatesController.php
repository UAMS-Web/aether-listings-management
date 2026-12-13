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
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewPolicy;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyGuardrail;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReplyTemplates;
use UAMSWeb\Aether\People\ListingsManagement\Replies\ReviewReplies;

/**
 * The reply templates page, for those who may change templates. Using one needs no permission of
 * its own: the reviews page offers them to everyone who writes replies.
 */
final class ReplyTemplatesController extends CpController
{
    public function index(ReviewPolicy $policy, ReplyTemplates $templates, ReplyGuardrail $guardrail): Response
    {
        $this->manager($policy);

        return Inertia::render('listings-management::ReplyTemplates', [
            'templates' => $templates->all(),
            'placeholders' => ReplyTemplates::PLACEHOLDERS,
            'guardrail' => ['warning' => $guardrail->warning(), 'checklist' => $guardrail->checklist()],
            'maxBytes' => ReviewReplies::MAX_BYTES,
            'saveUrl' => cp_route('listings-management.reviews.templates.save'),
            'deleteUrl' => cp_route('listings-management.reviews.templates.delete'),
            'reviewsUrl' => cp_route('listings-management.reviews'),
        ]);
    }

    public function save(Request $request, ReviewPolicy $policy, ReplyTemplates $templates, ReplyGuardrail $guardrail): RedirectResponse
    {
        $user = $this->manager($policy);

        // A template is wording that will be sent, so saving one takes the checklist a send takes
        if (! $guardrail->isComplete($request->input('checklist'))) {
            throw ValidationException::withMessages(['checklist' => 'Confirm every statement in the checklist before saving.']);
        }

        $name = Values::str($request->input('name'));
        $text = Values::str($request->input('text'));
        $why = $templates->refusal($name, $text);

        if ($why !== null) {
            return back()->withErrors(['template' => $why]);
        }

        $by = Values::str($user->getAuthIdentifier());
        $at = DateTimeImmutable::createFromInterface(Date::now());
        $id = $templates->save($request->filled('id') ? $request->integer('id') : null, $name, $text, $by, $at);

        if ($id === null) {
            return back()->withErrors(['template' => 'That template was deleted while you were editing it. Save again to keep this as a new one.']);
        }

        $guardrail->recordTemplate($id, $by, $text, $at);
        Toast::success('Template saved.');

        return back();
    }

    public function delete(Request $request, ReviewPolicy $policy, ReplyTemplates $templates): RedirectResponse
    {
        $this->manager($policy);
        $templates->delete($request->integer('id'));
        Toast::success('Template deleted.');

        return back();
    }

    private function manager(ReviewPolicy $policy): StatamicUser
    {
        $user = User::current();

        abort_if($user === null, 403);
        $policy->manageTemplates($user)->authorize();

        return $user;
    }
}
