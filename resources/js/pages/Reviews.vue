<script setup>
import { computed, nextTick, reactive, ref } from 'vue'
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Card, Header, Text } from '@statamic/cms/ui'

// Some Control Panel components render their props as HTML, so anything a reviewer, Google or an entry
// wrote is only ever put in a template here, which escapes it

const props = defineProps(['unconfigured', 'list', 'options', 'filters', 'can', 'guardrail', 'maxBytes', 'url', 'replyUrl', 'deleteUrl', 'acknowledgeUrl', 'flagUrl', 'errors'])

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

function visit(change) {
    const next = { ...props.filters, ...change }
    const query = Object.fromEntries(Object.entries(next).filter(([, value]) => value !== '' && value !== null && value !== undefined))

    router.get(props.url, query, { preserveScroll: true, preserveState: true })
}

// A filter change starts again at the first page
const choose = (key, value) => visit({ [key]: value === EVERY ? '' : value })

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
    drafts[key(row)] = { comment: row.reply?.comment ?? '', checklist: [] }
    focus('[data-reply-text]')
}

function askToDelete(row) {
    confirming.value = key(row)
    focus('[data-keep-reply]')
}

const names = (row) => `${row.rating} of 5 stars from ${row.reviewer ?? 'an anonymous reviewer'}`
const where = (row) => [row.providerTitle, row.locationTitle, row.createdAt].filter(Boolean).join(' · ')

const ready = (draft) => draft.comment.trim() !== '' && bytes(draft.comment) <= props.maxBytes && items.value.every(([item]) => draft.checklist.includes(item))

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
        },
    })
}

const send = (row) => post(row, props.replyUrl, { comment: drafts[key(row)].comment, checklist: [...drafts[key(row)].checklist] }, () => (open.value = ''))
const remove = (row) => post(row, props.deleteUrl, {}, () => (confirming.value = ''))

const problems = computed(() => [props.errors?.reply, props.errors?.checklist].filter(Boolean))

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

    <Header title="Listing reviews" icon="mail" />

    <Alert v-if="unconfigured" variant="error" text="Review scoping is not configured on this site, so only super users can see reviews." />

    <template v-if="list">
        <form class="mb-4 flex flex-wrap items-end gap-3" aria-label="Filters" @submit.prevent>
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

            <div v-if="row.reply" class="mt-2 rounded-lg border p-4">
                <p class="text-sm font-semibold">Reply. {{ state(row.reply) }}</p>
                <p style="white-space: pre-line">{{ row.reply.comment }}</p>
            </div>

            <template v-if="acted === key(row)">
                <Alert v-for="problem in problems" :key="problem" variant="error">{{ problem }}</Alert>
            </template>

            <div class="mt-3 flex flex-wrap gap-2">
                <Button v-if="can.acknowledge && !row.acknowledged" text="Mark as acknowledged" :disabled="busy" @click="post(row, acknowledgeUrl, {})" />
                <Button v-if="can.flag" :text="row.needsReply ? 'Mark as needing no reply' : 'Flag as needing a reply'" :disabled="busy" @click="post(row, flagUrl, { needs_reply: !row.needsReply })" />
                <template v-if="can.reply && row.canReply">
                    <Button v-if="open !== key(row)" :text="row.reply ? 'Edit reply' : 'Write a reply'" :disabled="busy" @click="start(row)" />
                    <Button v-if="row.reply && confirming !== key(row)" text="Delete reply" :disabled="busy" @click="askToDelete(row)" />
                </template>
            </div>

            <p v-if="can.reply && !row.canReply" class="mt-2 text-sm">A reply cannot be sent until the next review sweep records which Google account this listing belongs to.</p>

            <div v-if="confirming === key(row)" class="mt-3 flex flex-wrap items-center gap-2" role="group" aria-label="Confirm deletion">
                <span class="text-sm">Delete the public reply from Google?</span>
                <Button text="Delete it" :disabled="busy" @click="remove(row)" />
                <Button text="Keep it" data-keep-reply :disabled="busy" @click="confirming = ''" />
            </div>

            <form v-if="can.reply && row.canReply && open === key(row) && drafts[key(row)]" class="mt-3" aria-label="Reply" @submit.prevent="send(row)">
                <Alert variant="warning">{{ guardrail.warning }}</Alert>
                <label class="mt-2 flex flex-col text-sm">
                    Your reply
                    <textarea v-model="drafts[key(row)].comment" data-reply-text rows="4" class="rounded border px-2 py-1"></textarea>
                </label>
                <p class="text-sm" :role="bytes(drafts[key(row)].comment) > maxBytes ? 'alert' : undefined">{{ bytes(drafts[key(row)].comment) }} of {{ maxBytes }} bytes used.</p>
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
