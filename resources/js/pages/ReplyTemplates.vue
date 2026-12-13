<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, router } from '@statamic/cms/inertia'
import { Alert, Button, Card, Header, Text } from '@statamic/cms/ui'

// Some Control Panel components render their props as HTML, so what a person wrote is only ever put
// in a template here, which escapes it

const props = defineProps(['templates', 'placeholders', 'guardrail', 'maxBytes', 'saveUrl', 'deleteUrl', 'reviewsUrl', 'errors'])

// The template being written: null with the form closed, an id of null for a new one
const editing = ref(null)
const confirming = ref(null)
const busy = ref(false)

const bytes = (text) => new TextEncoder().encode(text ?? '').length
const items = computed(() => Object.entries(props.guardrail.checklist))
const problems = computed(() => [props.errors?.template, props.errors?.checklist].filter(Boolean))
const ready = computed(() => editing.value !== null && editing.value.name.trim() !== '' && editing.value.text.trim() !== '' && bytes(editing.value.text) <= props.maxBytes && items.value.every(([item]) => editing.value.checklist.includes(item)))

// A template deleted while it was being edited is saved as a new one
watch(() => props.templates, (templates) => {
    if (editing.value && editing.value.id !== null && !templates.some((template) => template.id === editing.value.id)) {
        editing.value.id = null
    }
})

// The button that was pressed goes away, so focus moves to what replaced it
const focus = (selector) => nextTick(() => document.querySelector(selector)?.focus())

function write(template) {
    editing.value = { id: template?.id ?? null, name: template?.name ?? '', text: template?.text ?? '', checklist: [] }
    focus('[data-template-name]')
}

function askToDelete(template) {
    confirming.value = template.id
    focus('[data-keep-template]')
}

function post(url, data, done) {
    busy.value = true
    router.post(url, data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            if (!Object.keys(page?.props?.errors ?? {}).length) {
                done()
            }
        },
        // The checklist is acknowledged again before every save
        onFinish: () => {
            busy.value = false
            if (editing.value) {
                editing.value.checklist = []
            }
        },
    })
}

const save = () => post(props.saveUrl, { id: editing.value.id, name: editing.value.name, text: editing.value.text, checklist: [...editing.value.checklist] }, () => (editing.value = null))
const remove = (template) => post(props.deleteUrl, { id: template.id }, () => (confirming.value = null))
</script>

<template>
    <Head title="Reply templates" />

    <Header title="Reply templates" icon="mail">
        <Button text="Back to reviews" :href="reviewsUrl" />
    </Header>

    <Text :text="`A template can hold ${placeholders.join(' and ')}, filled with the names from the review when it is inserted.`" class="mb-4" />

    <Alert v-for="problem in problems" :key="problem" variant="error">{{ problem }}</Alert>

    <Card v-for="template in templates" :key="template.id" class="mb-4">
        <h2 class="text-base font-semibold">{{ template.name }}</h2>
        <p style="white-space: pre-line">{{ template.text }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <Button text="Edit" :disabled="busy" @click="write(template)" />
            <Button v-if="confirming !== template.id" text="Delete" :disabled="busy" @click="askToDelete(template)" />
        </div>
        <div v-if="confirming === template.id" class="mt-3 flex flex-wrap items-center gap-2" role="group" aria-label="Confirm deletion">
            <span class="text-sm">Delete this template?</span>
            <Button text="Delete it" :disabled="busy" @click="remove(template)" />
            <Button text="Keep it" data-keep-template :disabled="busy" @click="confirming = null" />
        </div>
    </Card>

    <Text v-if="!templates.length" text="No templates yet." class="mb-4" />

    <Button v-if="!editing" text="New template" :disabled="busy" @click="write(null)" />

    <form v-else class="mt-3" :aria-label="editing.id === null ? 'New template' : 'Edit template'" @submit.prevent="save">
        <Alert variant="warning">{{ guardrail.warning }}</Alert>
        <label class="mt-2 flex flex-col text-sm">
            Name
            <input v-model="editing.name" data-template-name maxlength="255" class="rounded border px-2 py-1" />
        </label>
        <label class="mt-2 flex flex-col text-sm">
            Text
            <textarea v-model="editing.text" rows="4" class="rounded border px-2 py-1"></textarea>
        </label>
        <p class="text-sm" :role="bytes(editing.text) > maxBytes ? 'alert' : undefined">{{ bytes(editing.text) }} of {{ maxBytes }} bytes used.</p>
        <fieldset class="mt-2">
            <legend class="text-sm font-semibold">Confirm before saving</legend>
            <label v-for="[item, text] in items" :key="item" class="flex items-center gap-2 text-sm">
                <input v-model="editing.checklist" type="checkbox" :value="item" />
                {{ text }}
            </label>
        </fieldset>
        <div class="mt-2 flex gap-2">
            <Button type="submit" variant="primary" text="Save template" :disabled="busy || !ready" />
            <Button text="Cancel" :disabled="busy" @click="editing = null" />
        </div>
    </form>
</template>
