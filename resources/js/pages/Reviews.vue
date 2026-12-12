<script setup>
import { computed, reactive, ref } from 'vue'
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Header, Panel, Select, Text } from '@statamic/cms/ui'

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

    router.get(props.url, query, { preserveScroll: true })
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

function start(row) {
    open.value = key(row)
    drafts[key(row)] = { comment: row.reply?.comment ?? '', checklist: [] }
}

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
            <Select :model-value="filters.location || EVERY" :options="every('Every location', options.locations)" class="w-56" aria-label="Location" @update:model-value="(value) => choose('location', value)" />
            <Select :model-value="filters.provider || EVERY" :options="every('Every provider', options.providers)" class="w-56" aria-label="Provider" @update:model-value="(value) => choose('provider', value)" />
            <Select :model-value="filters.rating || EVERY" :options="ratings" class="w-40" aria-label="Rating" @update:model-value="(value) => choose('rating', value)" />
            <Select :model-value="filters.reply || EVERY" :options="replies" class="w-56" aria-label="Reply state" @update:model-value="(value) => choose('reply', value)" />
            <Select :model-value="filters.acknowledged || EVERY" :options="acknowledgement" class="w-56" aria-label="Acknowledgement" @update:model-value="(value) => choose('acknowledged', value)" />
            <Select :model-value="filters.needs_reply || EVERY" :options="need" class="w-56" aria-label="Needs a reply" @update:model-value="(value) => choose('needs_reply', value)" />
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

        <Panel v-for="row in list.rows" :key="key(row)" :heading="`${row.rating} of 5 stars from ${row.reviewer ?? 'an anonymous reviewer'}`" :subheading="[row.providerTitle, row.locationTitle, row.createdAt].filter(Boolean).join(' · ')" class="mb-4">
            <p class="whitespace-pre-line">{{ row.comment ?? 'A rating with no text.' }}</p>
            <p class="mt-2 text-sm">{{ row.acknowledged ? 'Acknowledged.' : 'Not acknowledged.' }} {{ row.needsReply ? 'Needs a reply.' : 'Needs no reply.' }}</p>

            <div v-if="row.reply" class="mt-2 border-s-4 ps-3">
                <p class="text-sm font-semibold">Reply. {{ state(row.reply) }}</p>
                <p class="whitespace-pre-line">{{ row.reply.comment }}</p>
            </div>

            <template v-if="acted === key(row)">
                <Alert v-for="problem in problems" :key="problem" variant="error" :text="problem" />
            </template>

            <div class="mt-3 flex flex-wrap gap-2">
                <Button v-if="can.acknowledge && !row.acknowledged" text="Mark as acknowledged" :disabled="busy" @click="post(row, acknowledgeUrl, {})" />
                <Button v-if="can.flag" :text="row.needsReply ? 'Mark as needing no reply' : 'Flag as needing a reply'" :disabled="busy" @click="post(row, flagUrl, { needs_reply: !row.needsReply })" />
                <template v-if="can.reply && row.replyable">
                    <Button v-if="open !== key(row)" :text="row.reply ? 'Edit reply' : 'Write a reply'" :disabled="busy" @click="start(row)" />
                    <Button v-if="row.reply && confirming !== key(row)" text="Delete reply" :disabled="busy" @click="confirming = key(row)" />
                </template>
            </div>

            <p v-if="can.reply && !row.replyable" class="mt-2 text-sm">A reply cannot be sent until the next review sweep records which Google account this listing belongs to.</p>

            <div v-if="confirming === key(row)" class="mt-3 flex flex-wrap items-center gap-2" role="group" aria-label="Confirm deletion">
                <span class="text-sm">Delete the public reply from Google?</span>
                <Button text="Delete it" :disabled="busy" @click="remove(row)" />
                <Button text="Keep it" :disabled="busy" @click="confirming = ''" />
            </div>

            <form v-if="can.reply && row.replyable && open === key(row) && drafts[key(row)]" class="mt-3" aria-label="Reply" @submit.prevent="send(row)">
                <Alert variant="warning" :text="guardrail.warning" />
                <label class="mt-2 flex flex-col text-sm">
                    Your reply
                    <textarea v-model="drafts[key(row)].comment" rows="4" class="rounded border px-2 py-1"></textarea>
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
                    <button type="submit" class="btn-primary" :disabled="busy || !ready(drafts[key(row)])">Send to Google</button>
                    <Button text="Cancel" :disabled="busy" @click="open = ''" />
                </div>
            </form>
        </Panel>

        <Text v-if="!list.rows.length" text="No reviews match." />

        <nav v-if="list.pages > 1" class="flex items-center gap-3" aria-label="Pages">
            <Button text="Previous page" :disabled="list.page <= 1" @click="visit({ page: list.page - 1 })" />
            <span class="text-sm">Page {{ list.page }} of {{ list.pages }}</span>
            <Button text="Next page" :disabled="list.page >= list.pages" @click="visit({ page: list.page + 1 })" />
        </nav>
    </template>
</template>
