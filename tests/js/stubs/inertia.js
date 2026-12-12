import { defineComponent } from 'vue';

// Stand-in for the Inertia exports a page imports: `router.get` records each visit so a test can read it.
export const visits = [];

export const router = {
    get: (url, query, options) => {
        visits.push({ url, query, options });
    },
};

export const Head = defineComponent({ props: ['title'], setup: () => () => null });
