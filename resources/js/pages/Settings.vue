<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, Link, router } from '@statamic/cms/inertia'
import { Alert, Button, Card, Header, Panel, Select, Table, TableCell, TableColumn, TableColumns, TableRow, TableRows, Text } from '@statamic/cms/ui'

const props = defineProps(['silos', 'production', 'notProduction', 'productionFix', 'credentialsSet', 'unreadable', 'saveUrl', 'queueUrl', 'activityUrl'])

const saved = () => Object.fromEntries(props.silos.map((silo) => [silo.name, silo.mode]))
const modes = reactive(saved())
// The page's state outlives a save, so take what the server now holds
watch(() => props.silos, () => Object.assign(modes, saved()))
// Only what was changed here is sent, so a page left open undoes nothing
const changed = computed(() => Object.fromEntries(props.silos.filter((silo) => modes[silo.name] !== silo.mode).map((silo) => [silo.name, modes[silo.name]])))
const notice = computed(() => ['This site is not production: a silo set to Live runs as a dry run here.', props.notProduction && `The reason: ${props.notProduction}.`, props.productionFix].filter(Boolean).join(' '))
const busy = ref(false)
const options = [
    { value: 'off', label: 'Off' },
    { value: 'dry-run', label: 'Dry run' },
    { value: 'live', label: 'Live' },
]

function post(url, data = {}) {
    busy.value = true
    router.post(url, data, { preserveScroll: true, onFinish: () => (busy.value = false) })
}
</script>

<template>
    <Head title="Listings Sync" />

    <Header title="Listings Sync" icon="sync">
        <Link :href="activityUrl">Activity log</Link>
        <Button variant="primary" text="Save modes" :disabled="busy || !(unreadable || Object.keys(changed).length)" @click="post(saveUrl, { modes: changed })" />
    </Header>

    <div class="space-y-6">
        <div v-if="unreadable || !credentialsSet || !production" class="space-y-4">
            <Alert v-if="unreadable" variant="error" text="The saved modes could not be read, so every silo is off. Save them again." />
            <Alert v-if="!credentialsSet" variant="warning" text="The Google credentials are not all set in the environment, so nothing is synced." />
            <!-- A fix is given only where the host is right, so this may be the live site and it writes nothing -->
            <Alert v-if="!production" :variant="productionFix ? 'warning' : 'default'">{{ notice }}</Alert>
        </div>

        <!-- Not the Listing component: its rows are read-only entries, and each row here holds an editable mode -->
        <Panel heading="Silos" subheading="A dry run logs what would change and writes nothing. The silos themselves are defined in configuration.">
            <Card>
                <Text v-if="!silos.length" text="No silo is configured." />
                <Table v-else>
                    <TableColumns>
                        <TableColumn>Silo</TableColumn>
                        <TableColumn>Brand</TableColumn>
                        <TableColumn>Provider account group</TableColumn>
                        <TableColumn>Location account group</TableColumn>
                        <TableColumn>Mode</TableColumn>
                    </TableColumns>
                    <TableRows>
                        <TableRow v-for="silo in silos" :key="silo.name">
                            <TableCell>{{ silo.name }}</TableCell>
                            <TableCell>{{ silo.brand ?? 'Default' }}</TableCell>
                            <TableCell>{{ silo.providerAccount || 'Not set' }}</TableCell>
                            <TableCell>{{ silo.locationAccount || 'Not set' }}</TableCell>
                            <TableCell>
                                <Select v-model="modes[silo.name]" :options="options" :aria-label="`Mode of ${silo.name}`" />
                            </TableCell>
                        </TableRow>
                    </TableRows>
                </Table>
            </Card>
        </Panel>

        <Panel heading="Sync every provider and location" subheading="Queues each one, spaced out, in the saved modes. Use it for a first run, or to check every listing against Google again.">
            <Card>
                <!-- A queued sync runs in the saved modes, so unsaved ones are saved or put back first -->
                <Button text="Queue a sync of everything" :disabled="busy || Object.keys(changed).length > 0" @click="post(queueUrl)" />
            </Card>
        </Panel>
    </div>
</template>
