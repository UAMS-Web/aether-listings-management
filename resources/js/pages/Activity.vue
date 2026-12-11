<script setup>
import { Head, Link, router } from '@statamic/cms/inertia'
import { Header, Panel, Select, Table, TableCell, TableColumn, TableColumns, TableRow, TableRows, Text } from '@statamic/cms/ui'

const props = defineProps(['recent', 'attention', 'actions', 'silos', 'action', 'silo', 'url', 'settingsUrl'])

const all = (values, label) => [{ value: '', label }, ...values.map((value) => ({ value, label: value }))]

function filter(change) {
    router.get(props.url, { action: props.action, silo: props.silo, ...change }, { preserveScroll: true })
}
</script>

<template>
    <Head title="Listing sync log" />

    <Header title="Listing sync log" icon="sync">
        <Link :href="settingsUrl">Settings</Link>
        <Select :model-value="action" :options="all(actions, 'Every action')" aria-label="Action" @update:model-value="(value) => filter({ action: value })" />
        <Select :model-value="silo" :options="all(silos, 'Every silo')" aria-label="Silo" @update:model-value="(value) => filter({ silo: value })" />
    </Header>

    <Panel
        v-for="list in [
            { heading: 'Needs attention', subheading: 'Listings left for a person or in error, until a later run for the same store code settles.', rows: attention, empty: 'Nothing needs attention.' },
            { heading: 'Recent activity', subheading: 'The newest entries. A listing that already matched is not listed.', rows: recent, empty: 'Nothing logged.' },
        ]"
        :key="list.heading"
        :heading="list.heading"
        :subheading="list.subheading"
    >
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
    </Panel>
</template>
