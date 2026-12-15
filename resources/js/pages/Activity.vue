<script setup>
import { Head, Link, router } from '@statamic/cms/inertia'
import { Alert, Card, Header, Panel, Select, Table, TableCell, TableColumn, TableColumns, TableRow, TableRows, Text } from '@statamic/cms/ui'

const props = defineProps(['unreadable', 'recent', 'attention', 'orphans', 'orphansUnreadable', 'actions', 'silos', 'action', 'silo', 'url', 'settingsUrl'])

// A dropdown takes no option with an empty value, so every one has its own
const EVERY = '*'
const all = (values, label) => [{ value: EVERY, label }, ...values.map((value) => ({ value, label: value }))]

function filter(change) {
    router.get(props.url, { action: props.action, silo: props.silo, ...change }, { preserveScroll: true })
}
</script>

<template>
    <Head title="Listings Sync Log" />

    <Header title="Listings Sync Log" icon="file-content-list">
        <Link :href="settingsUrl">Settings</Link>
    </Header>

    <div class="space-y-6">
        <div class="flex flex-wrap gap-2">
            <Select :model-value="action || EVERY" :options="all(actions, 'Every action')" class="w-48" aria-label="Action" @update:model-value="(value) => filter({ action: value === EVERY ? '' : value })" />
            <Select :model-value="silo || EVERY" :options="all(silos, 'Every silo')" class="w-48" aria-label="Silo" @update:model-value="(value) => filter({ silo: value === EVERY ? '' : value })" />
        </div>

        <div v-if="unreadable || orphansUnreadable" class="space-y-4">
            <Alert v-if="unreadable" variant="error" text="The log could not be read, so nothing is listed. The next run starts it over." />
            <Alert v-if="orphansUnreadable" variant="error" text="The orphan records could not be read, so no orphaned listings are listed." />
        </div>

        <Panel heading="Orphaned listings" subheading="Listings no published entry stands behind. A listing is closed on Google after 14 days, never deleted. A slug change is reported and left for a person.">
            <Card>
                <Text v-if="!orphans.length" text="No orphaned listings." />
                <Table v-else>
                    <TableColumns>
                        <TableColumn>Store code</TableColumn>
                        <TableColumn>Silo</TableColumn>
                        <TableColumn>Cause</TableColumn>
                        <TableColumn>Since</TableColumn>
                        <TableColumn>Status</TableColumn>
                    </TableColumns>
                    <TableRows>
                        <TableRow v-for="row in orphans" :key="row.store_code">
                            <TableCell>{{ row.store_code }}</TableCell>
                            <TableCell>{{ row.silo }}</TableCell>
                            <TableCell>{{ row.cause }}</TableCell>
                            <TableCell>{{ row.since }}</TableCell>
                            <TableCell>{{ row.closed ? 'Closed ' + row.closed : row.cause === 'slug changed' ? 'Needs a person' : row.days_left + ' days left' }}</TableCell>
                        </TableRow>
                    </TableRows>
                </Table>
            </Card>
        </Panel>

        <Panel
            v-for="list in [
                { heading: 'Needs attention', subheading: 'Listings left for a person or in error, until a later run for the same store code settles.', rows: attention, empty: 'Nothing needs attention.' },
                { heading: 'Recent activity', subheading: 'The newest entries. A listing that already matched is not listed.', rows: recent, empty: 'Nothing logged.' },
            ]"
            :key="list.heading"
            :heading="list.heading"
            :subheading="list.subheading"
        >
            <Card>
                <Text v-if="!list.rows.length" :text="list.empty" />
                <Table v-else>
                    <TableColumns>
                        <TableColumn>Time</TableColumn>
                        <TableColumn>Store code</TableColumn>
                        <TableColumn>Silo</TableColumn>
                        <TableColumn>Mode</TableColumn>
                        <TableColumn>Action</TableColumn>
                        <TableColumn>Detail</TableColumn>
                    </TableColumns>
                    <TableRows>
                        <TableRow v-for="(row, index) in list.rows" :key="index">
                            <TableCell>{{ row.time }}</TableCell>
                            <TableCell>{{ row.store_code }}</TableCell>
                            <TableCell>{{ row.silo }}</TableCell>
                            <TableCell>{{ row.mode }}</TableCell>
                            <TableCell>{{ row.action }}</TableCell>
                            <TableCell>{{ row.reason }}</TableCell>
                        </TableRow>
                    </TableRows>
                </Table>
            </Card>
        </Panel>
    </div>
</template>
