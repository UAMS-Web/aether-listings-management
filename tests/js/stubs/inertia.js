import { defineComponent, h } from 'vue';

// Stand-in for the Inertia exports a page imports: `router.get` and `router.post` record each visit so a
// test can read it.
export const visits = [];

export const router = {
    get: (url, query, options) => {
        visits.push({ url, query, options });
    },
    post: (url, data, options) => {
        visits.push({ url, data, options });
    },
};

export const Head = defineComponent({ props: ['title'], setup: () => () => null });
export const Link = defineComponent({ props: ['href'], setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()) });
