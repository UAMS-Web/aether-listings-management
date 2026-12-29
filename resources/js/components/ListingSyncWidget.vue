<script setup>
import { computed } from 'vue'
import { Link } from '@statamic/cms/inertia'
import { Alert, Text, Widget } from '@statamic/cms/ui'

const props = defineProps(['status', 'productionFix', 'quota', 'queue', 'outcomes', 'unreadable', 'settingsUrl', 'logUrl'])

const labels = { create: 'Created', update: 'Updated', review: 'Review', error: 'Error' }
const busiestDay = computed(() => Math.max(1, ...props.quota.days.map((day) => day.created)))
const busiestHour = computed(() => Math.max(1, ...(props.queue?.hours ?? []).map((hour) => hour.jobs)))
const busyHours = computed(() => (props.queue?.hours ?? []).filter((hour) => hour.jobs > 0))
const spent = computed(() => (props.quota.budget ? Math.min(100, (props.quota.today / props.quota.budget) * 100) : 100))

// The bars take the text color, so they follow the light and dark themes with no color of their own
const bar = (share) => ({ height: `${share * 100}%`, background: 'currentColor', opacity: 0.55 })
</script>

<template>
    <Widget title="Listing sync" icon="sync">
        <template #actions>
            <Link :href="settingsUrl">Settings</Link>
            <Link :href="logUrl">Log</Link>
        </template>

        <div class="space-y-4 p-4">
            <p class="font-semibold">{{ status.label }}<span v-if="status.detail"> ({{ status.detail }})</span></p>

            <Text v-if="productionFix" :text="productionFix" />

            <Alert v-if="unreadable" variant="error" text="The activity log could not be read, so no outcome is counted." />

            <section aria-label="Creates sent by this site">
                <Text :text="`${quota.today} of ${quota.budget} creates sent by this site today. Resets ${quota.resets}.`" />
                <div aria-hidden="true" style="height: 0.5rem; margin-top: 0.25rem; border: 1px solid currentColor; border-radius: 0.25rem">
                    <div :style="{ width: `${spent}%`, height: '100%', background: 'currentColor', opacity: 0.55 }"></div>
                </div>

                <ul aria-label="Creates by Pacific day" style="display: flex; gap: 0.5rem; margin-top: 0.75rem">
                    <li v-for="day in quota.days" :key="day.day" style="flex: 1; text-align: center">
                        <div aria-hidden="true" style="display: flex; align-items: flex-end; height: 2rem">
                            <div style="width: 100%" :style="bar(day.created / busiestDay)"></div>
                        </div>
                        <div class="text-sm">{{ day.created }}<span class="sr-only"> creates on</span></div>
                        <div class="text-sm">{{ day.day.slice(5) }}</div>
                    </li>
                </ul>
            </section>

            <section aria-label="Queue">
                <Text v-if="!queue" text="The queue cannot be counted on this queue driver, or could not be read." />
                <template v-else>
                    <Text :text="`${queue.ready} ready, ${queue.delayed} delayed${queue.atReset ? `, ${queue.atReset} of them to the reset` : ''}.`" />
                    <div aria-hidden="true" style="display: flex; align-items: flex-end; gap: 1px; height: 2rem; margin-top: 0.25rem; border-bottom: 1px solid currentColor">
                        <div v-for="(hour, index) in queue.hours" :key="index" style="flex: 1" :style="bar(hour.jobs / busiestHour)"></div>
                    </div>
                    <details>
                        <summary>Jobs by hour, next 24 hours</summary>
                        <Text v-if="!busyHours.length" text="None." />
                        <ul v-else>
                            <li v-for="hour in busyHours" :key="hour.hour">From {{ hour.hour }}: {{ hour.jobs }}</li>
                        </ul>
                    </details>
                </template>
            </section>

            <section aria-label="Outcomes in the last 24 hours">
                <Text text="Last 24 hours" />
                <ul style="display: flex; flex-wrap: wrap; gap: 1rem">
                    <li v-for="(count, action) in outcomes" :key="action">
                        <Link :href="`${logUrl}?action=${action}`">{{ labels[action] }}: {{ count }}</Link>
                    </li>
                </ul>
            </section>
        </div>
    </Widget>
</template>
