import { defineComponent, h } from 'vue';

// Stand-ins for the Statamic Control Panel components the pages import. They render the same
// semantic elements the real ones do (a heading per panel, a native table, a select with its
// accessible name), so the tests and the accessibility check read real markup. They do not
// reproduce the real components' own internals, which Statamic tests.

const body = (slots) => slots.default?.();

export const Header = defineComponent({
    props: ['title', 'icon'],
    setup: (props, { slots }) => () => h('header', [h('h1', props.title), slots.default?.()]),
});

// The real components render these props as HTML, so the stand-ins do too: a page that passes
// someone else's words to one fails its tests here as it would in the Control Panel.
export const Button = defineComponent({
    props: ['href', 'text'],
    setup: (props) => () => h(props.href ? 'a' : 'button', { href: props.href, innerHTML: props.text }),
});

export const Card = defineComponent({ setup: (_, { slots }) => () => h('div', body(slots)) });

export const Alert = defineComponent({
    props: ['variant', 'text'],
    setup: (props, { slots }) => () => (props.text ? h('div', { role: 'alert', innerHTML: props.text }) : h('div', { role: 'alert' }, body(slots))),
});

export const Panel = defineComponent({
    props: ['heading', 'subheading'],
    setup: (props, { slots }) => () => h('section', { 'aria-label': props.heading }, [h('h2', { innerHTML: props.heading }), props.subheading ? h('p', { innerHTML: props.subheading }) : null, slots.default?.()]),
});

export const Text = defineComponent({
    props: ['text'],
    setup: (props) => () => h('p', props.text),
});

export const Select = defineComponent({
    props: ['modelValue', 'options'],
    emits: ['update:modelValue'],
    inheritAttrs: false,
    setup: (props, { attrs, emit }) => () =>
        h(
            'select',
            { 'aria-label': attrs['aria-label'], value: props.modelValue, onChange: (event) => emit('update:modelValue', event.target.value) },
            props.options.map((option) => h('option', { value: option.value, selected: option.value === props.modelValue }, option.label)),
        ),
});

export const Table = defineComponent({ setup: (_, { slots }) => () => h('table', body(slots)) });
export const TableColumns = defineComponent({ setup: (_, { slots }) => () => h('thead', [h('tr', body(slots))]) });
export const TableColumn = defineComponent({ setup: (_, { slots }) => () => h('th', { scope: 'col' }, body(slots)) });
export const TableRows = defineComponent({ setup: (_, { slots }) => () => h('tbody', body(slots)) });
export const TableRow = defineComponent({ setup: (_, { slots }) => () => h('tr', body(slots)) });
export const TableCell = defineComponent({ setup: (_, { slots }) => () => h('td', body(slots)) });

export const CardPanel = defineComponent({ setup: (_, { slots }) => () => h('section', [h('div', body(slots))]) });

export const Icon = defineComponent({
    props: ['name'],
    setup: (props) => () => h('svg', { 'data-icon': props.name, 'aria-hidden': 'true' }),
});

export const Heading = defineComponent({
    props: ['text'],
    setup: (props) => () => h('h2', props.text),
});

export const Subheading = defineComponent({ setup: (_, { slots }) => () => h('p', body(slots)) });

export const Widget = defineComponent({
    props: ['title', 'icon'],
    setup: (props, { slots }) => () => h('section', { 'aria-label': props.title }, [h('h2', props.title), slots.actions?.(), slots.default?.()]),
});
