<script setup>
import { Head } from '@statamic/cms/inertia'
import { CardPanel, Header, Heading, Icon, Subheading } from '@statamic/cms/ui'

/**
 * The Listings Management landing screen: each screen the user may open, in one panel, laid out as
 * Statamic's utilities index is. The server sends only the screens the user may open.
 */
defineProps({
    // [{ title, description, url, icon }]
    screens: { type: Array, default: () => [] },
})
</script>

<template>
    <Head title="Listings Management" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header title="Listings Management" icon="map-search" />

        <CardPanel>
            <div class="starting-style-transition-children flex flex-wrap">
                <a
                    v-for="screen in screens"
                    :key="screen.url"
                    :href="screen.url"
                    class="group w-full items-start rounded-md border border-transparent px-2 py-3 hover:bg-gray-100 md:flex lg:w-1/2 lg:p-4 dark:hover:bg-gray-800"
                >
                    <Icon :name="screen.icon" class="mt-1 mb-2 me-4 size-6 text-gray-400" />
                    <div class="flex-1 md:me-6">
                        <Heading size="lg" :text="screen.title" />
                        <Subheading>{{ screen.description }}</Subheading>
                    </div>
                </a>
            </div>
        </CardPanel>
    </div>
</template>
