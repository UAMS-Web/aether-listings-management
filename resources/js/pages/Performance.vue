<script setup>
import { computed } from 'vue'
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Header, Panel, Select, Table, TableCell, TableColumn, TableColumns, TableRow, TableRows, Text } from '@statamic/cms/ui'

const props = defineProps(['unconfigured', 'report', 'filters', 'noServiceLine', 'url', 'exportUrl', 'lagDays'])

// A dropdown takes no option with an empty value, so every one has its own
const EVERY = '*'
const options = (values, label) => [{ value: EVERY, label }, ...values.map((option) => ({ value: option.value, label: option.label }))]

const types = [
    { value: EVERY, label: 'Location and provider listings' },
    { value: 'location', label: 'Location listings only' },
    { value: 'provider', label: 'Provider listings only' },
]

function apply(change) {
    const next = { ...props.filters, ...change }
    const query = {}

    for (const [key, value] of Object.entries(next)) {
        if (key === 'compare') {
            query.compare = value ? '1' : '0'
        } else if (value !== '' && value !== null && value !== undefined) {
            query[key] = value
        }
    }

    router.get(props.url, query, { preserveScroll: true })
}

const choose = (key, value) => apply({ [key]: value === EVERY ? '' : value })

const WIDTH = 640
const HEIGHT = 160
const PAD = 8

// The points of the days that are final, in runs so a day Google has not finalized breaks the line instead of dropping it to zero
function runs(series, top, count) {
    const result = []
    let current = []

    series.forEach((point, index) => {
        if (point.value === null) {
            if (current.length) {
                result.push(current)
                current = []
            }
            return
        }

        const x = count < 2 ? WIDTH / 2 : PAD + (index / (count - 1)) * (WIDTH - PAD * 2)
        const y = HEIGHT - PAD - (top === 0 ? 0 : (point.value / top) * (HEIGHT - PAD * 2))
        current.push(`${x.toFixed(1)},${y.toFixed(1)}`)
    })

    if (current.length) {
        result.push(current)
    }

    return result
}

const charts = computed(() =>
    (props.report?.measures ?? []).map((measure) => {
        const values = [...measure.series, ...measure.previous].map((point) => point.value ?? 0)
        const top = Math.max(0, ...values)

        return {
            ...measure,
            top,
            current: runs(measure.series, top, measure.series.length),
            before: runs(measure.previous, top, measure.previous.length),
            change: props.report.coverage.comparable ? change(measure.total, measure.previousTotal) : 'Not compared, because the two periods are not both covered in full',
            rows: measure.series.map((point, index) => ({ date: point.date, value: point.value, previous: measure.previous[index]?.value ?? null, previousDate: measure.previous[index]?.date ?? '' })),
        }
    }),
)

function change(total, previous) {
    if (previous === null || previous === undefined) {
        return ''
    }

    if (previous === 0) {
        return total === 0 ? 'No change from the previous period' : 'Up from none in the previous period'
    }

    const percent = Math.round(((total - previous) / previous) * 100)

    return percent === 0 ? 'No change from the previous period' : `${percent > 0 ? 'Up' : 'Down'} ${Math.abs(percent)}% from the previous period`
}

const format = (value) => (value === null ? 'Not final' : new Intl.NumberFormat().format(value))

// A total never adds the listings of two owners, so with several owners each row below counts one owner's listings
const perOwner = computed(() => !props.report?.combined)
const ownerNote = computed(() => (perOwner.value ? ' A row counts the listings of one owner, and the owner is named in it.' : ''))

const rollupTables = computed(() => [
    ...(perOwner.value ? [{ key: 'owners', heading: 'By owner', note: 'Each owner’s listings, totalled on their own. Owners are never added together.', rows: props.report?.owners ?? [] }] : []),
    { key: 'clinics', heading: 'By clinic', note: `A clinic counts its location listing and its providers’ listings there.${ownerNote.value}`, rows: props.report?.clinics ?? [] },
    { key: 'serviceLines', heading: 'By service line', note: `A listing counts in every service line it has, so these rows overlap and do not add up to the total of its owner.${ownerNote.value}`, rows: props.report?.serviceLines ?? [] },
    { key: 'locations', heading: 'By listing', note: 'Each listing on its own.', rows: props.report?.locations ?? [] },
])

const measureLabels = computed(() => props.report?.measureColumns ?? [])

</script>

<template>
    <Head title="Listings Statistics" />

    <Header title="Listings Statistics" icon="chart-monitoring-indicator">
        <Button v-if="exportUrl" :href="exportUrl" text="Export CSV" />
    </Header>

    <p v-if="exportUrl" class="mb-4 text-sm" data-export-limit>The export is for authorized UAMS staff analyzing data for internal use. Do not pass the file outside UAMS.</p>

    <Alert v-if="unconfigured" variant="error" text="Review scoping is not configured on this site, so only super users can see listing statistics." />

    <template v-if="report">
        <form class="mb-4 flex flex-wrap items-end gap-3" aria-label="Filters" @submit.prevent>
            <label class="flex flex-col text-sm">
                From
                <input type="date" class="rounded border px-2 py-1" :value="filters.from" :max="filters.to" @change="apply({ from: $event.target.value })" />
            </label>
            <label class="flex flex-col text-sm">
                To
                <input type="date" class="rounded border px-2 py-1" :value="filters.to" :min="filters.from" @change="apply({ to: $event.target.value })" />
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" :checked="filters.compare" @change="apply({ compare: $event.target.checked })" />
                Compare with the previous period of the same length
            </label>
            <Select v-if="report.options.owners.length > 1" :model-value="filters.owner || EVERY" :options="options(report.options.owners, 'Every owner')" class="w-56" aria-label="Owner" @update:model-value="(value) => choose('owner', value)" />
            <Select :model-value="filters.clinic || EVERY" :options="options(report.options.clinics, 'Every clinic')" class="w-56" aria-label="Clinic" @update:model-value="(value) => choose('clinic', value)" />
            <Select :model-value="filters.provider || EVERY" :options="options(report.options.providers, 'Every provider')" class="w-56" aria-label="Provider" @update:model-value="(value) => choose('provider', value)" />
            <Select :model-value="filters.service_line || EVERY" :options="options(report.options.serviceLines, 'Every service line')" class="w-56" aria-label="Service line" @update:model-value="(value) => choose('service_line', value)" />
            <Select :model-value="filters.type || EVERY" :options="types" class="w-64" aria-label="Listing type" @update:model-value="(value) => choose('type', value)" />
        </form>

        <Text :text="`Showing ${report.listings} listings from ${report.from} to ${report.to}.`" class="mb-2" />
        <Text :text="`Google settles each day's figures over about ${lagDays} days. Days newer than ${report.finalThrough} are not final: they are marked, left out of the totals, and not drawn as zero.`" class="mb-2" />
        <Text v-if="report.unread" :text="`${report.unread} listings have not been read from Google yet and show no figures.`" class="mb-2" />
        <Text v-for="(line, index) in report.coverage.summary" :key="`coverage-${index}`" :text="line" class="mb-2" />
        <Text text="Every figure is the sum of listing-level values over the listings of one owner. A person who sees two listings counts twice, so impressions are listing impressions and not people." class="mb-2" />
        <Alert v-if="perOwner" variant="warning" class="mb-4" text="These listings belong to more than one owner, so no figure adds them together and no chart is drawn. Each owner has its own total below. Choose an owner to see its chart." />
        <Text v-else :text="`Totals count the ${report.listings} listings shown, which all belong to one owner.`" class="mb-4" />

        <Panel v-for="chart in charts" :key="chart.key" :heading="chart.label" :subheading="chart.description" class="mb-4">
            <figure>
                <p class="mb-2 text-2xl font-semibold">
                    {{ format(chart.total) }}
                    <span v-if="chart.previousTotal !== null" class="text-sm font-normal">(previous period: {{ format(chart.previousTotal) }}. {{ chart.change }}.)</span>
                </p>
                <svg role="img" :viewBox="`0 0 ${WIDTH} ${HEIGHT}`" class="w-full" :aria-labelledby="`chart-${chart.key}-title`">
                    <title :id="`chart-${chart.key}-title`">{{ chart.label }} per day, {{ report.from }} to {{ report.to }}. Highest day {{ format(chart.top) }}. The table below lists each day.</title>
                    <polyline v-for="(points, index) in chart.before" :key="`b${index}`" :points="points.join(' ')" fill="none" stroke="currentColor" stroke-dasharray="4 4" stroke-width="1.5" opacity="0.5" />
                    <polyline v-for="(points, index) in chart.current" :key="`c${index}`" :points="points.join(' ')" fill="none" stroke="currentColor" stroke-width="2" />
                    <circle v-for="(points, index) in chart.current.filter((run) => run.length === 1)" :key="`d${index}`" :cx="points[0].split(',')[0]" :cy="points[0].split(',')[1]" r="2.5" fill="currentColor" />
                </svg>
                <figcaption class="text-sm">Solid line: {{ report.from }} to {{ report.to }}.<template v-if="chart.before.length"> Dashed line: the previous period.</template> Gaps are days that are not final.</figcaption>
            </figure>
            <details class="mt-2">
                <summary class="cursor-pointer text-sm">Show the figures for each day</summary>
                <Table>
                    <TableColumns>
                        <TableColumn>Day</TableColumn>
                        <TableColumn>{{ chart.label }}</TableColumn>
                        <TableColumn v-if="chart.before.length || chart.previousTotal !== null">Day of the previous period</TableColumn>
                        <TableColumn v-if="chart.before.length || chart.previousTotal !== null">Previous period</TableColumn>
                    </TableColumns>
                    <TableRows>
                        <TableRow v-for="row in chart.rows" :key="row.date">
                            <TableCell>{{ row.date }}</TableCell>
                            <TableCell>{{ format(row.value) }}</TableCell>
                            <TableCell v-if="chart.previousTotal !== null">{{ row.previousDate }}</TableCell>
                            <TableCell v-if="chart.previousTotal !== null">{{ row.previous === null && row.previousDate === '' ? '' : format(row.previous) }}</TableCell>
                        </TableRow>
                    </TableRows>
                </Table>
            </details>
        </Panel>

        <Panel v-for="rollup in rollupTables" :key="rollup.key" :heading="rollup.heading" :subheading="rollup.note" class="mb-4">
            <Text v-if="!rollup.rows.length" text="No listings match." />
            <Table v-else>
                <TableColumns>
                    <TableColumn>Name</TableColumn>
                    <TableColumn>Listings</TableColumn>
                    <TableColumn v-for="measure in measureLabels" :key="measure.key">{{ measure.label }}</TableColumn>
                </TableColumns>
                <TableRows>
                    <TableRow v-for="row in rollup.rows" :key="row.id">
                        <TableCell>{{ row.label }}</TableCell>
                        <TableCell>{{ row.listings }}</TableCell>
                        <TableCell v-for="measure in measureLabels" :key="measure.key">{{ format(row.totals[measure.key]) }}</TableCell>
                    </TableRow>
                </TableRows>
            </Table>
        </Panel>
    </template>
</template>
