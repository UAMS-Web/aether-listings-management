<script setup>
import { computed, nextTick, reactive, ref } from 'vue'
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Card, Header, Text } from '@statamic/cms/ui'

// Some Control Panel components render their props as HTML, so anything a reviewer, Google or an entry
// wrote is only ever put in a template here, which escapes it

const props = defineProps(['unconfigured', 'list', 'options', 'filters', 'can', 'guardrail', 'maxBytes', 'url', 'replyUrl', 'deleteUrl', 'acknowledgeUrl', 'flagUrl', 'errors', 'approval', 'draftUrl', 'submitUrl', 'approveUrl', 'rejectUrl', 'sendUrl', 'templates', 'templatesUrl', 'assignable', 'me', 'assignUrl', 'assignApproverUrl'])

// A dropdown takes no option with an empty value, so every one has its own
const EVERY = '*'
const every = (label, values) => [{ value: EVERY, label }, ...values]

const ratings = every('Any rating', [5, 4, 3, 2, 1].map((stars) => ({ value: String(stars), label: `${stars} of 5 stars` })))
const replies = every('Any reply state', [
    { value: 'none', label: 'No reply' },
    { value: 'replied', label: 'Replied' },
    { value: 'pending', label: 'Reply waiting for Google' },
    { value: 'rejected', label: 'Reply rejected by Google' },
])
const acknowledgement = every('Acknowledged or not', [
    { value: 'yes', label: 'Acknowledged' },
    { value: 'no', label: 'Not acknowledged' },
])
const need = every('Needing a reply or not', [
    { value: 'yes', label: 'Needs a reply' },
    { value: 'no', label: 'Needs no reply' },
])

const queues = computed(() => every('Every review', [
    { value: 'mine', label: 'Assigned to me' },
    { value: 'unassigned', label: 'Not assigned' },
    ...(props.approval && props.can.approve ? [{ value: 'approval', label: 'Waiting for approval' }] : []),
]))
const waits = every('Any time waiting', [
    { value: '1', label: 'Waiting 1 day or more' },
    { value: '3', label: 'Waiting 3 days or more' },
    { value: '7', label: 'Waiting 7 days or more' },
])
const approvalOwners = every('Anyone or no one', [
    { value: 'me', label: 'Asked of me' },
    { value: 'unassigned', label: 'Asked of nobody' },
])

// The person chosen keeps their place in the list even where they can no longer be chosen
const choices = (list, id, name) => (id && !list.some((one) => one.value === id) ? [{ value: id, label: `${name} (no longer eligible)` }, ...list] : list)

function visit(change) {
    const next = { ...props.filters, ...change }
    const query = Object.fromEntries(Object.entries(next).filter(([, value]) => value !== '' && value !== null && value !== undefined))

    router.get(props.url, query, { preserveScroll: true, preserveState: true })
}

// A filter change starts again at the first page
const choose = (key, value) => visit({ [key]: value === EVERY ? '' : value })
// Leaving the approval queue leaves its own filters behind
const chooseQueue = (value) => visit({ queue: value === EVERY ? '' : value, waiting: '', approver: '' })

// What is being written, by review: its text and the statements ticked
const drafts = reactive({})
const open = ref('')
const confirming = ref('')
const acted = ref('')
const busy = ref(false)

const key = (row) => `${row.location}|${row.reviewId}`
const bytes = (text) => new TextEncoder().encode(text ?? '').length
const items = computed(() => Object.entries(props.guardrail.checklist))

// The button that was pressed goes away, so focus moves to what replaced it
const focus = (selector) => nextTick(() => document.querySelector(selector)?.focus())

function start(row) {
    open.value = key(row)
    step.value = null
    drafts[key(row)] = { comment: row.draft?.comment ?? row.reply?.comment ?? '', version: row.draft?.version ?? 0, checklist: [] }
    focus('[data-reply-text]')
}

function askToDelete(row) {
    confirming.value = key(row)
    focus('[data-keep-reply]')
}

const names = (row) => `${row.rating} of 5 stars from ${row.reviewer ?? 'an anonymous reviewer'}`
const where = (row) => [row.providerTitle, row.locationTitle, row.createdAt].filter(Boolean).join(' · ')

// A word in braces is a placeholder a template left unfilled, and such a reply is not sent
const unfilled = (text) => (text ?? '').match(/\{[A-Za-z_]+\}/)?.[0]

const ready = (draft) => draft.comment.trim() !== '' && !unfilled(draft.comment) && bytes(draft.comment) <= props.maxBytes && items.value.every(([item]) => draft.checklist.includes(item))

// A placeholder with no name to fill it stays, for the writer to see and replace
function insert(row, event) {
    const template = (props.templates ?? []).find((one) => String(one.id) === event.target.value)
    event.target.value = ''

    if (!template) {
        return
    }

    const filled = template.text.replace(/\{(location|provider)\}/g, (placeholder, name) => row.names?.[name] ?? placeholder)
    const written = drafts[key(row)].comment
    drafts[key(row)].comment = written.trim() === '' ? filled : `${written}\n${filled}`
    focus('[data-reply-text]')
}

function post(row, url, data, done = () => {}) {
    busy.value = true
    acted.value = key(row)
    router.post(url, { location: row.location, review: row.reviewId, ...data }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            if (!Object.keys(page?.props?.errors ?? {}).length) {
                done()
            }
        },
        // The checklist is acknowledged again before every send
        onFinish: () => {
            busy.value = false
            if (drafts[key(row)]) {
                drafts[key(row)].checklist = []
            }
            ticked.value = []
        },
    })
}

const send = (row) => post(row, props.replyUrl, { comment: drafts[key(row)].comment, checklist: [...drafts[key(row)].checklist] }, () => (open.value = ''))
const remove = (row) => post(row, props.deleteUrl, {}, () => (confirming.value = ''))

// The approval path: the step being confirmed, by review, and the statements ticked for it
const steps = {
    submit: { label: 'Submit for approval', url: () => props.submitUrl },
    approve: { label: 'Approve this reply', url: () => props.approveUrl },
    send: { label: 'Send to Google', url: () => props.sendUrl },
}
const step = ref(null)
const ticked = ref([])
const confirmed = computed(() => items.value.every(([item]) => ticked.value.includes(item)))

function offered(row) {
    if (!row.draft || row.draft.stale) {
        return []
    }

    return [
        props.can.draft && row.draft.state === 'draft' ? 'submit' : null,
        props.can.approve && row.draft.state === 'submitted' && !row.draft.mine ? 'approve' : null,
        props.can.send && row.draft.state === 'approved' && row.canReply ? 'send' : null,
    ].filter(Boolean)
}

function ask(row, name) {
    open.value = ''
    ticked.value = []
    step.value = { key: key(row), name }
    focus('[data-step] input')
}

const take = (row) => post(row, steps[step.value.name].url(), { version: row.draft.version, checklist: [...ticked.value] }, () => (step.value = null))
const saveDraft = (row) => post(row, props.draftUrl, { comment: drafts[key(row)].comment, version: drafts[key(row)].version }, () => (open.value = ''))
const sendBack = (row) => post(row, props.rejectUrl, { version: row.draft.version }, () => (step.value = null))
const writable = (draft) => draft.comment.trim() !== '' && bytes(draft.comment) <= props.maxBytes

// What a step did, by the state it left the reply in
const steps_taken = {
    draft: 'Saved as a draft',
    submitted: 'Submitted for approval',
    approved: 'Approved',
    posted: 'Sent to Google',
    rejected: 'Sent, then rejected by Google',
    returned: 'Returned to draft',
    deleted: 'Deleted from Google',
    superseded: 'Not sent, replaced by a later change,',
    canceled: 'Not sent, canceled,',
    failed: 'Not confirmed by Google, asked',
}

const stages = {
    draft: 'Draft.',
    submitted: 'Waiting for approval.',
    approved: 'Approved, not sent yet.',
}

const problems = computed(() => [props.errors?.reply, props.errors?.checklist, props.errors?.assignment].filter(Boolean))

const state = (reply) => {
    if (reply.state === 'PENDING') {
        return 'Waiting for Google to review it.'
    }

    if (reply.state === 'REJECTED') {
        return reply.violation ? `Rejected by Google: ${reply.violation}.` : 'Rejected by Google.'
    }

    return 'Published.'
}
</script>

<template>
    <Head title="Listing reviews" />

    <Header title="Listing reviews" icon="mail">
        <Button v-if="templatesUrl" text="Reply templates" :href="templatesUrl" />
    </Header>

    <Alert v-if="unconfigured" variant="error" text="Review scoping is not configured on this site, so only super users can see reviews." />

    <template v-if="list">
        <form class="mb-4 flex flex-wrap items-end gap-3" aria-label="Filters" @submit.prevent>
            <label v-if="assignable" class="flex flex-col text-sm">
                Queue
                <select class="rounded border px-2 py-1" name="queue" :value="filters.queue || EVERY" @change="chooseQueue($event.target.value)">
                    <option v-for="option in queues" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <template v-if="assignable && filters.queue === 'approval'">
                <label class="flex flex-col text-sm">
                    Time waiting
                    <select class="rounded border px-2 py-1" name="waiting" :value="filters.waiting || EVERY" @change="choose('waiting', $event.target.value)">
                        <option v-for="option in waits" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </label>
                <label class="flex flex-col text-sm">
                    Approval asked of
                    <select class="rounded border px-2 py-1" name="approver" :value="filters.approver || EVERY" @change="choose('approver', $event.target.value)">
                        <option v-for="option in approvalOwners" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </label>
            </template>
            <label class="flex flex-col text-sm">
                Location
                <select class="rounded border px-2 py-1" name="location" :value="filters.location || EVERY" @change="choose('location', $event.target.value)">
                    <option v-for="option in every('Every location', options.locations)" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Provider
                <select class="rounded border px-2 py-1" name="provider" :value="filters.provider || EVERY" @change="choose('provider', $event.target.value)">
                    <option v-for="option in every('Every provider', options.providers)" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Rating
                <select class="rounded border px-2 py-1" name="rating" :value="filters.rating || EVERY" @change="choose('rating', $event.target.value)">
                    <option v-for="option in ratings" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Reply state
                <select class="rounded border px-2 py-1" name="reply" :value="filters.reply || EVERY" @change="choose('reply', $event.target.value)">
                    <option v-for="option in replies" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Acknowledgement
                <select class="rounded border px-2 py-1" name="acknowledged" :value="filters.acknowledged || EVERY" @change="choose('acknowledged', $event.target.value)">
                    <option v-for="option in acknowledgement" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Needs a reply
                <select class="rounded border px-2 py-1" name="needs_reply" :value="filters.needs_reply || EVERY" @change="choose('needs_reply', $event.target.value)">
                    <option v-for="option in need" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-sm">
                Written from
                <input type="date" class="rounded border px-2 py-1" :value="filters.from" :max="filters.to" @change="visit({ from: $event.target.value })" />
            </label>
            <label class="flex flex-col text-sm">
                Written to
                <input type="date" class="rounded border px-2 py-1" :value="filters.to" :min="filters.from" @change="visit({ to: $event.target.value })" />
            </label>
        </form>

        <Text :text="list.total === 1 ? '1 review.' : `${list.total} reviews.`" class="mb-4" />

        <Card v-for="row in list.rows" :key="key(row)" class="mb-4">
            <h2 class="text-base font-semibold">{{ names(row) }}</h2>
            <p class="mb-2 text-sm">{{ where(row) }}</p>
            <p style="white-space: pre-line">{{ row.comment ?? 'A rating with no text.' }}</p>
            <p class="mt-2 text-sm">{{ row.acknowledged ? 'Acknowledged.' : 'Not acknowledged.' }} {{ row.needsReply ? 'Needs a reply.' : 'Needs no reply.' }}</p>

            <div v-if="row.assignment" class="mt-2 flex flex-wrap items-end gap-3 text-sm" data-assignment>
                <p>{{ row.assignment.assignee ? `Assigned to ${row.assignment.assignee}.` : 'Not assigned.' }}<template v-if="row.assignment.approver"> Approval asked of {{ row.assignment.approver }}.</template></p>
                <label v-if="row.assignment.assignees" class="flex flex-col">
                    Assign to
                    <select class="rounded border px-2 py-1" name="assignee" :value="row.assignment.assigneeId ?? ''" :disabled="busy" @change="post(row, assignUrl, { user: $event.target.value })">
                        <option value="">Nobody</option>
                        <option v-for="one in choices(row.assignment.assignees, row.assignment.assigneeId, row.assignment.assignee)" :key="one.value" :value="one.value">{{ one.label }}</option>
                    </select>
                </label>
                <label v-if="row.assignment.approvers" class="flex flex-col">
                    Ask to approve
                    <select class="rounded border px-2 py-1" name="approver" :value="row.assignment.approverId ?? ''" :disabled="busy" @change="post(row, assignApproverUrl, { user: $event.target.value })">
                        <option value="">Nobody in particular</option>
                        <option v-for="one in choices(row.assignment.approvers, row.assignment.approverId, row.assignment.approver)" :key="one.value" :value="one.value">{{ one.label }}</option>
                    </select>
                </label>
            </div>

            <div v-if="row.reply" class="mt-2 rounded-lg border p-4">
                <p class="text-sm font-semibold">Reply. {{ state(row.reply) }}</p>
                <p style="white-space: pre-line">{{ row.reply.comment }}</p>
            </div>

            <div v-if="approval && row.draft" class="mt-2 rounded-lg border p-4" data-draft>
                <p class="text-sm font-semibold">Unsent reply. {{ stages[row.draft.state] }}</p>
                <p style="white-space: pre-line">{{ row.draft.comment }}</p>
                <p class="mt-1 text-sm">Written by {{ row.draft.writtenBy }}.<template v-if="row.draft.submittedBy"> Checklist confirmed by {{ row.draft.submittedBy }} on {{ row.draft.submittedAt }}.</template><template v-if="row.draft.approvedBy"> Approved by {{ row.draft.approvedBy }}.</template></p>
                <p v-if="row.draft.stale" class="text-sm">The review changed after this reply was written. Edit the reply before it goes further.</p>
                <p v-if="can.approve && row.draft.mine && row.draft.state === 'submitted'" class="text-sm">You wrote this reply, so someone else has to approve it.</p>
            </div>

            <details v-if="row.history?.length" class="mt-2 text-sm" data-history>
                <summary>Reply history ({{ row.history.length }})</summary>
                <ol class="mt-1">
                    <li v-for="(entry, index) in row.history" :key="index" class="mt-1">
                        <p>{{ steps_taken[entry.to] }}<template v-if="entry.version"> (version {{ entry.version }})</template><template v-if="entry.by"> by {{ entry.by }}</template> on {{ entry.at }} UTC.</p>
                        <p v-if="entry.comment" style="white-space: pre-line">{{ entry.comment }}</p>
                    </li>
                </ol>
            </details>

            <template v-if="acted === key(row)">
                <Alert v-for="problem in problems" :key="problem" variant="error">{{ problem }}</Alert>
            </template>

            <div class="mt-3 flex flex-wrap gap-2">
                <Button v-if="can.acknowledge && !row.acknowledged" text="Mark as acknowledged" :disabled="busy" @click="post(row, acknowledgeUrl, {})" />
                <Button v-if="can.flag" :text="row.needsReply ? 'Mark as needing no reply' : 'Flag as needing a reply'" :disabled="busy" @click="post(row, flagUrl, { needs_reply: !row.needsReply })" />
                <template v-if="can.reply && row.canReply">
                    <Button v-if="!approval && open !== key(row)" :text="row.reply ? 'Edit reply' : 'Write a reply'" :disabled="busy" @click="start(row)" />
                    <Button v-if="row.reply && confirming !== key(row)" text="Delete reply" :disabled="busy" @click="askToDelete(row)" />
                </template>
                <template v-if="approval">
                    <Button v-if="can.draft && open !== key(row)" :text="row.draft ? 'Edit draft' : 'Write a draft'" :disabled="busy" @click="start(row)" />
                    <Button v-for="name in offered(row)" :key="name" :text="steps[name].label" :disabled="busy" @click="ask(row, name)" />
                    <Button v-if="can.approve && row.draft && row.draft.state !== 'draft'" text="Return to draft" :disabled="busy" @click="sendBack(row)" />
                </template>
            </div>

            <form v-if="approval && step && step.key === key(row) && row.draft" class="mt-3" data-step :aria-label="steps[step.name].label" @submit.prevent="take(row)">
                <Alert variant="warning">{{ guardrail.warning }}</Alert>
                <p class="mt-2" style="white-space: pre-line">{{ row.draft.comment }}</p>
                <fieldset class="mt-2">
                    <legend class="text-sm font-semibold">Confirm before going on</legend>
                    <label v-for="[item, text] in items" :key="item" class="flex items-center gap-2 text-sm">
                        <input v-model="ticked" type="checkbox" :value="item" />
                        {{ text }}
                    </label>
                </fieldset>
                <div class="mt-2 flex gap-2">
                    <Button type="submit" variant="primary" :text="steps[step.name].label" :disabled="busy || !confirmed" />
                    <Button text="Cancel" :disabled="busy" @click="step = null" />
                </div>
            </form>

            <form v-if="approval && can.draft && open === key(row) && drafts[key(row)]" class="mt-3" aria-label="Draft" @submit.prevent="saveDraft(row)">
                <Alert variant="warning">{{ guardrail.warning }}</Alert>
                <label v-if="templates?.length" class="mt-2 flex flex-col text-sm">
                    Insert a template
                    <select class="rounded border px-2 py-1" data-template @change="insert(row, $event)">
                        <option value="">Choose a template</option>
                        <option v-for="template in templates" :key="template.id" :value="String(template.id)">{{ template.name }}</option>
                    </select>
                </label>
                <label class="mt-2 flex flex-col text-sm">
                    Your reply
                    <textarea v-model="drafts[key(row)].comment" data-reply-text rows="4" class="rounded border px-2 py-1"></textarea>
                </label>
                <p class="text-sm" :role="bytes(drafts[key(row)].comment) > maxBytes ? 'alert' : undefined">{{ bytes(drafts[key(row)].comment) }} of {{ maxBytes }} bytes used.</p>
                <p v-if="unfilled(drafts[key(row)].comment)" class="text-sm" role="alert">Replace {{ unfilled(drafts[key(row)].comment) }} before this reply is sent.</p>
                <div class="mt-2 flex gap-2">
                    <Button type="submit" variant="primary" text="Save draft" :disabled="busy || !writable(drafts[key(row)])" />
                    <Button text="Cancel" :disabled="busy" @click="open = ''" />
                </div>
            </form>

            <p v-if="can.reply && !row.canReply" class="mt-2 text-sm">A reply cannot be sent until the next review sweep records which Google account this listing belongs to.</p>

            <div v-if="confirming === key(row)" class="mt-3 flex flex-wrap items-center gap-2" role="group" aria-label="Confirm deletion">
                <span class="text-sm">Delete the public reply from Google?</span>
                <Button text="Delete it" :disabled="busy" @click="remove(row)" />
                <Button text="Keep it" data-keep-reply :disabled="busy" @click="confirming = ''" />
            </div>

            <form v-if="!approval && can.reply && row.canReply && open === key(row) && drafts[key(row)]" class="mt-3" aria-label="Reply" @submit.prevent="send(row)">
                <Alert variant="warning">{{ guardrail.warning }}</Alert>
                <label v-if="templates?.length" class="mt-2 flex flex-col text-sm">
                    Insert a template
                    <select class="rounded border px-2 py-1" data-template @change="insert(row, $event)">
                        <option value="">Choose a template</option>
                        <option v-for="template in templates" :key="template.id" :value="String(template.id)">{{ template.name }}</option>
                    </select>
                </label>
                <label class="mt-2 flex flex-col text-sm">
                    Your reply
                    <textarea v-model="drafts[key(row)].comment" data-reply-text rows="4" class="rounded border px-2 py-1"></textarea>
                </label>
                <p class="text-sm" :role="bytes(drafts[key(row)].comment) > maxBytes ? 'alert' : undefined">{{ bytes(drafts[key(row)].comment) }} of {{ maxBytes }} bytes used.</p>
                <p v-if="unfilled(drafts[key(row)].comment)" class="text-sm" role="alert">Replace {{ unfilled(drafts[key(row)].comment) }} before this reply is sent.</p>
                <fieldset class="mt-2">
                    <legend class="text-sm font-semibold">Confirm before sending</legend>
                    <label v-for="[item, text] in items" :key="item" class="flex items-center gap-2 text-sm">
                        <input v-model="drafts[key(row)].checklist" type="checkbox" :value="item" />
                        {{ text }}
                    </label>
                </fieldset>
                <div class="mt-2 flex gap-2">
                    <Button type="submit" variant="primary" text="Send to Google" :disabled="busy || !ready(drafts[key(row)])" />
                    <Button text="Cancel" :disabled="busy" @click="open = ''" />
                </div>
            </form>
        </Card>

        <Text v-if="!list.rows.length" text="No reviews match." />

        <nav v-if="list.pages > 1" class="flex items-center gap-3" aria-label="Pages">
            <Button text="Previous page" :disabled="list.page <= 1" @click="visit({ page: list.page - 1 })" />
            <span class="text-sm">Page {{ list.page }} of {{ list.pages }}</span>
            <Button text="Next page" :disabled="list.page >= list.pages" @click="visit({ page: list.page + 1 })" />
        </nav>
    </template>
</template>
