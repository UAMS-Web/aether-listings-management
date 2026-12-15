// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import axe from 'axe-core';
import { beforeEach, describe, expect, it } from 'vitest';
import Reviews from '../../resources/js/pages/Reviews.vue';
import { visits } from './stubs/inertia.js';

const row = (overrides = {}) => ({
    location: 'locations/2',
    reviewId: 'r1',
    rating: 4,
    comment: 'Kind staff',
    reviewer: 'A Person',
    createdAt: '2026-03-01',
    locationTitle: 'West Clinic',
    providerTitle: null,
    reply: null,
    acknowledged: false,
    needsReply: true,
    canReply: true,
    ...overrides,
});

const filters = (overrides = {}) => ({ location: '', provider: '', rating: '', reply: '', from: '', to: '', acknowledged: '', needs_reply: '', queue: '', waiting: '', approver: '', ...overrides });

const page = (props = {}) =>
    mount(Reviews, {
        props: {
            unconfigured: false,
            list: { rows: [row()], total: 1, page: 1, pages: 1 },
            options: { locations: [{ value: 'west', label: 'West Clinic' }], providers: [] },
            filters: filters(),
            can: { reply: true, acknowledge: true, flag: true },
            guardrail: { warning: 'A reply is public.', checklist: { no_patient: 'No patient.', no_health_information: 'No health information.' } },
            maxBytes: 10,
            url: '/reviews',
            replyUrl: '/reviews/reply',
            deleteUrl: '/reviews/delete-reply',
            acknowledgeUrl: '/reviews/acknowledge',
            flagUrl: '/reviews/flag',
            errors: {},
            ...props,
        },
        attachTo: document.body,
    });

const button = (wrapper, text) => wrapper.findAll('button').find((found) => found.text() === text);
const send = (wrapper) => wrapper.get('button[type="submit"]');

// Ticks every statement in the open reply form
const confirm = async (wrapper) => {
    for (const box of wrapper.findAll('form[aria-label="Reply"] input[type="checkbox"]')) {
        await box.setValue(true);
    }
};

beforeEach(() => {
    visits.length = 0;
    document.body.innerHTML = '';
});

const draft = (overrides = {}) => ({ state: 'submitted', comment: 'Thanks', version: 2, writtenBy: 'Ann', submittedBy: 'Ann', submittedAt: '2026-03-20', approvedBy: null, mine: false, stale: false, ...overrides });

const gated = (drafted, can = {}) =>
    page({
        approval: true,
        draftUrl: '/reviews/draft',
        submitUrl: '/reviews/submit',
        approveUrl: '/reviews/approve',
        rejectUrl: '/reviews/reject',
        sendUrl: '/reviews/send',
        can: { reply: true, acknowledge: true, flag: true, draft: true, approve: true, send: true, ...can },
        list: { rows: [row({ draft: drafted })], total: 1, page: 1, pages: 1 },
    });

describe('the reviews page with approval on', () => {
    it('offers no reply in one step, and saves a draft without the checklist', async () => {
        const wrapper = gated(null);

        expect(button(wrapper, 'Write a reply')).toBeUndefined();
        await button(wrapper, 'Write a draft').trigger('click');
        await wrapper.get('form[aria-label="Draft"] textarea').setValue('Thanks');
        await wrapper.get('form[aria-label="Draft"]').trigger('submit');

        expect(visits.at(-1)).toMatchObject({ url: '/reviews/draft', data: { comment: 'Thanks', version: 0 } });
    });

    it.each([
        ['draft', 'Submit for approval', '/reviews/submit'],
        ['submitted', 'Approve this reply', '/reviews/approve'],
        ['approved', 'Send to Google', '/reviews/send'],
    ])('takes a %s reply on with the checklist confirmed and the version shown', async (state, label, url) => {
        const wrapper = gated(draft({ state }));

        await button(wrapper, label).trigger('click');
        const form = wrapper.get('form[data-step]');
        expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined();

        for (const box of form.findAll('input[type="checkbox"]')) {
            await box.setValue(true);
        }

        await form.trigger('submit');

        expect(visits.at(-1)).toMatchObject({ url, data: { version: 2, checklist: ['no_patient', 'no_health_information'] } });
    });

    it('offers a writer no approval of their own reply', () => {
        const wrapper = gated(draft({ mine: true }));

        expect(button(wrapper, 'Approve this reply')).toBeUndefined();
        expect(wrapper.text()).toContain('someone else has to approve it');
    });

    it('returns a submitted reply to draft', async () => {
        const wrapper = gated(draft());

        await button(wrapper, 'Return to draft').trigger('click');

        expect(visits.at(-1)).toMatchObject({ url: '/reviews/reject', data: { version: 2 } });
    });

    it('offers no step for a reply the review has moved past', () => {
        const wrapper = gated(draft({ state: 'approved', stale: true }));

        expect(button(wrapper, 'Send to Google')).toBeUndefined();
        expect(wrapper.text()).toContain('The review changed');
    });

    it('has no accessibility violations', async () => {
        const wrapper = gated(draft());
        await button(wrapper, 'Approve this reply').trigger('click');

        const results = await axe.run(wrapper.element.parentElement, { rules: { region: { enabled: false } } });

        expect(results.violations).toEqual([]);
    });
});

describe('the reviews page', () => {
    it('shows the reviewer, the rating, the text and where the review belongs', () => {
        const text = page({ list: { rows: [row({ providerTitle: 'Ann' })], total: 1, page: 1, pages: 1 } }).text();

        expect(text).toContain('4 of 5 stars from A Person');
        expect(text).toContain('Ann · West Clinic · 2026-03-01');
        expect(text).toContain('Kind staff');
        expect(text).toContain('1 review.');
        expect(text).toContain('Needs a reply.');
    });

    it('names an anonymous reviewer and a rating with no text as such', () => {
        const text = page({ list: { rows: [row({ reviewer: null, comment: null })], total: 2, page: 1, pages: 1 } }).text();

        expect(text).toContain('from an anonymous reviewer');
        expect(text).toContain('A rating with no text.');
        expect(text).toContain('2 reviews.');
    });

    it.each([
        ['PENDING', null, 'Waiting for Google to review it.'],
        ['REJECTED', null, 'Rejected by Google.'],
        ['REJECTED', 'PII', 'Rejected by Google: PII.'],
        ['APPROVED', null, 'Published.'],
    ])('states what Google says of a %s reply', (state, violation, words) => {
        const text = page({ list: { rows: [row({ reply: { comment: 'Thanks', state, violation } })], total: 1, page: 1, pages: 1 } }).text();

        expect(text).toContain(words);
        expect(text).toContain('Thanks');
    });

    it('shows markup from a reviewer, an entry or Google as text and never as elements', async () => {
        const hostile = '<img src=x onerror=alert(1)>';
        const wrapper = page({
            list: { rows: [row({ reviewer: hostile, comment: hostile, locationTitle: hostile, providerTitle: hostile, reply: { comment: hostile, state: 'REJECTED', violation: hostile } })], total: 1, page: 1, pages: 1 },
            options: { locations: [{ value: 'west', label: hostile }], providers: [{ value: 'ann', label: hostile }] },
            errors: { reply: hostile },
        });

        await button(wrapper, 'Edit reply').trigger('click');
        await confirm(wrapper);
        await wrapper.get('form[aria-label="Reply"]').trigger('submit');

        expect(wrapper.findAll('img')).toHaveLength(0);
        expect(wrapper.text()).toContain(`from ${hostile}`);
        expect(wrapper.findAll('[role="alert"]').map((alert) => alert.text())).toContain(hostile);
    });

    it('moves focus to what a pressed button opens', async () => {
        const wrapper = page({ list: { rows: [row({ reply: { comment: 'Old', state: 'APPROVED', violation: null } })], total: 1, page: 1, pages: 1 } });

        await button(wrapper, 'Edit reply').trigger('click');
        await wrapper.vm.$nextTick();
        expect(document.activeElement).toBe(wrapper.get('textarea').element);

        await button(wrapper, 'Delete reply').trigger('click');
        await wrapper.vm.$nextTick();
        expect(document.activeElement.textContent).toBe('Keep it');
    });

    it('offers only the controls the user holds', () => {
        const wrapper = page({ can: { reply: false, acknowledge: false, flag: false } });

        for (const name of ['Write a reply', 'Mark as acknowledged', 'Mark as needing no reply']) {
            expect(button(wrapper, name)).toBeUndefined();
        }
    });

    it('sends an acknowledgement and a flag for the review', async () => {
        const wrapper = page({ list: { rows: [row({ needsReply: false })], total: 1, page: 1, pages: 1 } });

        await button(wrapper, 'Mark as acknowledged').trigger('click');
        visits[0].options.onFinish();
        await wrapper.vm.$nextTick();
        await button(wrapper, 'Flag as needing a reply').trigger('click');

        expect(visits.map((visit) => [visit.url, visit.data])).toEqual([
            ['/reviews/acknowledge', { location: 'locations/2', review: 'r1' }],
            ['/reviews/flag', { location: 'locations/2', review: 'r1', needs_reply: true }],
        ]);
    });

    it('sends only with every statement ticked and the text within the byte budget', async () => {
        const wrapper = page();

        await button(wrapper, 'Write a reply').trigger('click');
        expect(wrapper.text()).toContain('A reply is public.');
        await wrapper.get('textarea').setValue('Thanks');
        expect(wrapper.text()).toContain('6 of 10 bytes used.');
        expect(send(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.findAll('form[aria-label="Reply"] input[type="checkbox"]')[0].setValue(true);
        expect(send(wrapper).attributes('disabled')).toBeDefined();

        await confirm(wrapper);
        expect(send(wrapper).attributes('disabled')).toBeUndefined();

        // Five characters of two bytes each fit; one more byte does not
        await wrapper.get('textarea').setValue('é'.repeat(5));
        expect(send(wrapper).attributes('disabled')).toBeUndefined();
        await wrapper.get('textarea').setValue(`${'é'.repeat(5)}!`);
        expect(send(wrapper).attributes('disabled')).toBeDefined();
        await wrapper.get('textarea').setValue('  ');
        expect(send(wrapper).attributes('disabled')).toBeDefined();
    });

    it('asks for the checklist again after every send, and keeps the text when the send failed', async () => {
        const wrapper = page();

        await button(wrapper, 'Write a reply').trigger('click');
        await wrapper.get('textarea').setValue('Thanks');
        await confirm(wrapper);
        await wrapper.get('form[aria-label="Reply"]').trigger('submit');

        expect(visits[0].url).toBe('/reviews/reply');
        expect(visits[0].data).toEqual({ location: 'locations/2', review: 'r1', comment: 'Thanks', checklist: ['no_patient', 'no_health_information'] });

        visits[0].options.onSuccess({ props: { errors: { reply: 'Google refused.' } } });
        visits[0].options.onFinish();
        await wrapper.setProps({ errors: { reply: 'Google refused.' } });

        expect(wrapper.get('textarea').element.value).toBe('Thanks');
        expect(wrapper.text()).toContain('Google refused.');
        expect(send(wrapper).attributes('disabled')).toBeDefined();
    });

    it('closes the form once a reply was taken', async () => {
        const wrapper = page({ list: { rows: [row({ reply: { comment: 'Old', state: 'APPROVED', violation: null } })], total: 1, page: 1, pages: 1 } });

        await button(wrapper, 'Edit reply').trigger('click');
        expect(wrapper.get('textarea').element.value).toBe('Old');
        await confirm(wrapper);
        await wrapper.get('form[aria-label="Reply"]').trigger('submit');
        visits[0].options.onSuccess({ props: { errors: {} } });
        visits[0].options.onFinish();
        await wrapper.vm.$nextTick();

        expect(wrapper.find('textarea').exists()).toBe(false);
    });

    it('asks before deleting a reply', async () => {
        const wrapper = page({ list: { rows: [row({ reply: { comment: 'Old', state: 'APPROVED', violation: null } })], total: 1, page: 1, pages: 1 } });

        await button(wrapper, 'Delete reply').trigger('click');
        expect(visits).toHaveLength(0);
        await button(wrapper, 'Keep it').trigger('click');
        expect(button(wrapper, 'Delete it')).toBeUndefined();

        await button(wrapper, 'Delete reply').trigger('click');
        await button(wrapper, 'Delete it').trigger('click');

        expect([visits[0].url, visits[0].data]).toEqual(['/reviews/delete-reply', { location: 'locations/2', review: 'r1' }]);
    });

    it('says why a reply cannot be sent to a listing with no known account', () => {
        const wrapper = page({ list: { rows: [row({ canReply: false })], total: 1, page: 1, pages: 1 } });

        expect(button(wrapper, 'Write a reply')).toBeUndefined();
        expect(wrapper.text()).toContain('until the next review sweep');
    });

    it('visits with the chosen filters, starting at the first page', async () => {
        const wrapper = page({ filters: filters({ rating: '5' }), list: { rows: [], total: 30, page: 2, pages: 2 } });

        await wrapper.get('select[name="location"]').setValue('west');
        await wrapper.get('select[name="rating"]').setValue('*');
        await button(wrapper, 'Previous page').trigger('click');

        expect(visits.map((visit) => visit.query)).toEqual([{ rating: '5', location: 'west' }, {}, { rating: '5', page: 1 }]);
        expect(wrapper.text()).toContain('No reviews match.');
        expect(button(wrapper, 'Next page').attributes('disabled')).toBeDefined();
    });

    it('warns a user when scoping is not set up, and shows nothing else', () => {
        const wrapper = page({ unconfigured: true, list: null, options: null });

        expect(wrapper.get('[role="alert"]').text()).toContain('only super users');
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('passes the accessibility check with a reply form and a confirmation open', async () => {
        const wrapper = page({ list: { rows: [row({ reply: { comment: 'Old', state: 'APPROVED', violation: null } })], total: 30, page: 1, pages: 2 } });

        await button(wrapper, 'Edit reply').trigger('click');
        await button(wrapper, 'Delete reply').trigger('click');

        const results = await axe.run(document.body, { rules: { region: { enabled: false } } });

        expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });
});

describe('reply templates on the reviews page', () => {
    const templates = [{ id: 7, name: 'Thanks', text: 'Thank you for visiting {location} and {provider}.' }];
    const writing = async (names) => {
        const wrapper = page({ templates, maxBytes: 500, list: { rows: [row({ names })], total: 1, page: 1, pages: 1 } });
        await button(wrapper, 'Write a reply').trigger('click');

        return wrapper;
    };
    const text = (wrapper) => wrapper.get('form[aria-label="Reply"] textarea').element.value;

    it('fills a template with the names on the review', async () => {
        const wrapper = await writing({ location: 'West Clinic', provider: 'Ann Example' });

        await wrapper.get('select[data-template]').setValue('7');

        expect(text(wrapper)).toBe('Thank you for visiting West Clinic and Ann Example.');
    });

    it('adds a template after what is already written', async () => {
        const wrapper = await writing({ location: 'West Clinic', provider: 'Ann Example' });
        await wrapper.get('form[aria-label="Reply"] textarea').setValue('Hello.');

        await wrapper.get('select[data-template]').setValue('7');

        expect(text(wrapper)).toBe('Hello.\nThank you for visiting West Clinic and Ann Example.');
    });

    it('will not send while a placeholder is unfilled', async () => {
        const wrapper = await writing({ location: 'West Clinic', provider: null });

        await wrapper.get('select[data-template]').setValue('7');
        await confirm(wrapper);

        expect(text(wrapper)).toContain('{provider}');
        expect(wrapper.text()).toContain('Replace {provider} before this reply is sent.');
        expect(send(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.get('form[aria-label="Reply"] textarea').setValue('Thank you.');

        expect(send(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('fills a template into a draft where replies are approved', async () => {
        const wrapper = page({
            templates,
            maxBytes: 500,
            approval: true,
            draftUrl: '/reviews/draft',
            can: { reply: true, draft: true },
            list: { rows: [row({ names: { location: 'West Clinic', provider: 'Ann Example' }, draft: null })], total: 1, page: 1, pages: 1 },
        });
        await button(wrapper, 'Write a draft').trigger('click');

        await wrapper.get('form[aria-label="Draft"] select[data-template]').setValue('7');

        expect(wrapper.get('form[aria-label="Draft"] textarea').element.value).toBe('Thank you for visiting West Clinic and Ann Example.');
    });

    it('offers no list where there is no template, and links the templates page to those who may change them', () => {
        expect(page().find('select[data-template]').exists()).toBe(false);
        expect(page().find('a').exists()).toBe(false);
        expect(page({ templatesUrl: '/reviews/templates' }).get('a').attributes('href')).toBe('/reviews/templates');
    });

    it('links the reply history of deleted reviews', () => {
        const link = page({ historyUrl: '/reviews/history' }).get('a');

        expect(link.attributes('href')).toBe('/reviews/history');
        expect(link.text()).toBe('Reply history of deleted reviews');
    });
});

describe('the history of a reply', () => {
    const step = (from, to, extra = {}) => ({ from, to, by: 'Ann', at: '2026-03-20 10:00', comment: 'Thank you', ...extra });
    const shown = (history) => page({ list: { rows: [row({ history })], total: 1, page: 1, pages: 1 } });

    it.each([
        [null, 'draft', 'Saved as a draft'],
        ['draft', 'draft', 'Saved as a draft'],
        ['draft', 'submitted', 'Submitted for approval'],
        ['submitted', 'returned', 'Returned to draft'],
        ['approved', 'returned', 'Returned to draft'],
        ['submitted', 'approved', 'Approved'],
        ['approved', 'posted', 'Sent to Google'],
        [null, 'rejected', 'Sent, then rejected by Google'],
        ['posted', 'deleted', 'Deleted from Google'],
        ['submitted', 'expired', 'Closed when the review expired here'],
        [null, 'removed', 'Closed when Google removed the review'],
    ])('describes the step from %s to %s', (from, to, words) => {
        expect(shown([step(from, to)]).get('[data-history] li').text()).toContain(`${words} by Ann on 2026-03-20 10:00 UTC.`);
    });

    it('lists the steps in order with their text as text, and names nobody where nobody asked', () => {
        const wrapper = shown([step(null, 'draft', { comment: '<b>bold</b>' }), step('draft', 'posted', { by: null, comment: null })]);

        expect(wrapper.get('summary').text()).toBe('Reply history (2)');
        expect(wrapper.find('b').exists()).toBe(false);
        expect(wrapper.findAll('[data-history] li')[1].text()).toBe('Sent to Google on 2026-03-20 10:00 UTC.');
    });

    it('names a change made on Google with nobody beside it', () => {
        expect(shown([step('posted', 'changed', { by: null })]).get('[data-history] li').text()).toContain('Changed on Google, outside this add-on, on 2026-03-20 10:00 UTC.');
    });

    it('shows no history on a review with none', () => {
        expect(page().find('[data-history]').exists()).toBe(false);
    });
});

describe('assignment and the queues', () => {
    const assignment = (overrides = {}) => ({ assignee: null, assigneeId: null, approver: null, approverId: null, ...overrides });
    const assigning = (held, props = {}) =>
        page({ assignable: true, assignUrl: '/reviews/assign', assignApproverUrl: '/reviews/assign-approver', list: { rows: [row({ assignment: held })], total: 1, page: 1, pages: 1 }, ...props });
    const options = (select) => select.findAll('option').map((option) => option.text());

    it('shows who a review and its approval are assigned to, and offers no choice to someone who may not assign', () => {
        const wrapper = assigning(assignment({ assignee: 'Ann', assigneeId: 'ann', approver: 'Ben', approverId: 'ben' }));

        expect(wrapper.get('[data-assignment] p').text()).toBe('Assigned to Ann. Approval asked of Ben.');
        expect(wrapper.findAll('[data-assignment] select')).toHaveLength(0);
        expect(assigning(assignment()).get('[data-assignment] p').text()).toBe('Not assigned.');
    });

    it('assigns a review and asks for an approval from the people offered', async () => {
        const choices = [{ value: 'ann', label: 'Ann' }];
        const wrapper = assigning(assignment({ assignees: choices, approvers: [{ value: 'ben', label: 'Ben' }] }));

        await wrapper.get('select[name="assignee"]').setValue('ann');

        expect(visits.at(-1)).toMatchObject({ url: '/reviews/assign', data: { location: 'locations/2', review: 'r1', user: 'ann' } });

        visits.at(-1).options.onFinish();
        await wrapper.vm.$nextTick();
        await wrapper.get('[data-assignment] select[name="approver"]').setValue('ben');

        expect(visits.at(-1)).toMatchObject({ url: '/reviews/assign-approver', data: { user: 'ben' } });
    });

    it('keeps an assigned person who can no longer be chosen in the list, marked', () => {
        const wrapper = assigning(assignment({ assignee: 'Cal', assigneeId: 'cal', assignees: [{ value: 'ann', label: 'Ann' }] }));

        expect(options(wrapper.get('select[name="assignee"]'))).toEqual(['Nobody', 'Cal (no longer eligible)', 'Ann']);
        expect(wrapper.get('select[name="assignee"]').element.value).toBe('cal');
    });

    it('offers no queue where nothing can be assigned', () => {
        expect(page().find('select[name="queue"]').exists()).toBe(false);
        expect(page().find('[data-assignment]').exists()).toBe(false);
    });

    it('offers the approval queue only to someone who approves, with approval on', () => {
        const queues = (props) => options(assigning(assignment(), props).get('select[name="queue"]'));
        const may = { reply: true, acknowledge: true, flag: true, approve: true };

        expect(queues({})).toEqual(['Every review', 'Assigned to me', 'Not assigned']);
        expect(queues({ approval: true, can: may })).toContain('Waiting for approval');
        expect(queues({ approval: true })).not.toContain('Waiting for approval');
    });

    it('narrows the approval queue, and leaves its filters behind with it', async () => {
        const wrapper = assigning(assignment(), { approval: true, filters: filters({ queue: 'approval', waiting: '3', approver: 'me' }), can: { approve: true } });

        await wrapper.get('form[aria-label="Filters"] select[name="waiting"]').setValue('7');
        expect(visits.at(-1).query).toEqual({ queue: 'approval', waiting: '7', approver: 'me' });

        await wrapper.get('form[aria-label="Filters"] select[name="approver"]').setValue('unassigned');
        expect(visits.at(-1).query).toEqual({ queue: 'approval', waiting: '3', approver: 'unassigned' });

        await wrapper.get('select[name="queue"]').setValue('mine');
        expect(visits.at(-1).query).toEqual({ queue: 'mine' });
    });
});
