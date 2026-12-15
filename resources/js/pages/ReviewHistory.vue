<script setup>
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Card, Header, Text } from '@statamic/cms/ui'
import { stepsTaken } from '../reply-steps.js'

// Some Control Panel components render their props as HTML, so the reply text and the names here are
// only ever put in a template, which escapes them

const props = defineProps(['unconfigured', 'list', 'url', 'reviewsUrl'])

const visit = (page) => router.get(props.url, { page }, { preserveScroll: true, preserveState: true })
</script>

<template>
    <Head title="Reply history of deleted reviews" />

    <Header title="Reply history of deleted reviews" icon="mail">
        <Button text="Listings Reviews" :href="reviewsUrl" />
    </Header>

    <Text text="The steps taken on replies to reviews that expired here or that Google removed. The reviews themselves are not kept." />

    <Alert v-if="unconfigured" variant="error" text="Review scoping is not configured on this site, so only super users can see reviews." />

    <template v-if="list">
        <Card v-for="row in list.rows" :key="`${row.location}|${row.reviewId}`" class="mb-4" data-closed-review>
            <h2 class="font-semibold">{{ row.listings.length ? row.listings.join(', ') : row.location }}</h2>
            <p class="text-sm">Review {{ row.reviewId }} at {{ row.location }}</p>
            <ol class="mt-2 text-sm">
                <li v-for="(entry, index) in row.steps" :key="index" class="mt-1">
                    <p>{{ stepsTaken[entry.to] }}<template v-if="entry.version"> (version {{ entry.version }})</template><template v-if="entry.by"> by {{ entry.by }}</template> on {{ entry.at }} UTC.</p>
                    <p v-if="entry.comment" style="white-space: pre-line">{{ entry.comment }}</p>
                </li>
            </ol>
        </Card>

        <Text v-if="!list.rows.length" text="No reply history of a deleted review is kept that you may see." />

        <nav v-if="list.pages > 1" class="flex items-center gap-3" aria-label="Pages">
            <Button text="Previous page" :disabled="list.page <= 1" @click="visit(list.page - 1)" />
            <span class="text-sm">Page {{ list.page }} of {{ list.pages }}</span>
            <Button text="Next page" :disabled="list.page >= list.pages" @click="visit(list.page + 1)" />
        </nav>
    </template>
</template>
