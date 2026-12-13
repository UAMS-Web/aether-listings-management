// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import axe from 'axe-core';
import { beforeEach, describe, expect, it } from 'vitest';
import ReplyTemplates from '../../resources/js/pages/ReplyTemplates.vue';
import { visits } from './stubs/inertia.js';

const page = (props = {}) =>
    mount(ReplyTemplates, {
        props: {
            templates: [{ id: 7, name: 'Thanks', text: 'Thank you.' }],
            placeholders: ['{location}', '{provider}'],
            guardrail: { warning: 'A reply is public.', checklist: { no_patient: 'No patient.' } },
            maxBytes: 20,
            saveUrl: '/templates/save',
            deleteUrl: '/templates/delete',
            reviewsUrl: '/reviews',
            errors: {},
            ...props,
        },
        attachTo: document.body,
    });

const button = (wrapper, text) => wrapper.findAll('button').find((found) => found.text() === text);
const submit = (wrapper) => wrapper.get('button[type="submit"]');

beforeEach(() => {
    visits.length = 0;
    document.body.innerHTML = '';
});

describe('the reply templates page', () => {
    it('saves a new template only with the checklist confirmed', async () => {
        const wrapper = page();
        await button(wrapper, 'New template').trigger('click');
        await wrapper.get('input[data-template-name]').setValue('Sorry');
        await wrapper.get('textarea').setValue('We are sorry.');

        expect(submit(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.get('input[type="checkbox"]').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(visits.at(-1)).toMatchObject({ url: '/templates/save', data: { id: null, name: 'Sorry', text: 'We are sorry.', checklist: ['no_patient'] } });
    });

    it('edits a template under its own id, within the byte limit', async () => {
        const wrapper = page();
        await button(wrapper, 'Edit').trigger('click');
        await wrapper.get('input[type="checkbox"]').setValue(true);

        expect(submit(wrapper).attributes('disabled')).toBeUndefined();

        await wrapper.get('textarea').setValue('x'.repeat(21));

        expect(submit(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.get('textarea').setValue('Thanks again.');
        await wrapper.get('form').trigger('submit');

        expect(visits.at(-1).data).toMatchObject({ id: 7, text: 'Thanks again.' });
    });

    it('saves a template deleted while being edited as a new one', async () => {
        const wrapper = page();
        await button(wrapper, 'Edit').trigger('click');
        await wrapper.setProps({ templates: [] });
        await wrapper.get('input[type="checkbox"]').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(visits.at(-1).data).toMatchObject({ id: null, name: 'Thanks', text: 'Thank you.' });
    });

    it('asks before deleting', async () => {
        const wrapper = page();
        await button(wrapper, 'Delete').trigger('click');

        expect(visits).toHaveLength(0);

        await button(wrapper, 'Delete it').trigger('click');

        expect(visits.at(-1)).toMatchObject({ url: '/templates/delete', data: { id: 7 } });
    });

    it('shows what a person wrote as text, and why a save was refused', () => {
        const wrapper = page({ templates: [{ id: 1, name: '<img src=x>', text: '<b>bold</b>' }], errors: { template: 'The template has no text.' } });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('b').exists()).toBe(false);
        expect(wrapper.text()).toContain('The template has no text.');
    });

    it('has no accessibility violations', async () => {
        const wrapper = page();
        await button(wrapper, 'New template').trigger('click');

        const results = await axe.run(wrapper.element.parentElement, { rules: { region: { enabled: false } } });

        expect(results.violations).toEqual([]);
    });
});
