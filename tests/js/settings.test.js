// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';
import Settings from '../../resources/js/pages/Settings.vue';
import { visits } from './stubs/inertia.js';

const silo = (name, mode = 'dry-run') => ({ name, brand: null, providerAccount: 'accounts/1', locationAccount: 'accounts/2', mode });

const settings = (overrides = {}) =>
    mount(Settings, {
        props: { silos: [silo('uams'), silo('partner', 'live')], production: true, credentialsSet: true, unreadable: false, saveUrl: '/save', queueUrl: '/queue', activityUrl: '/activity', ...overrides },
    });

beforeEach(() => {
    visits.length = 0;
});

describe('the sync settings screen', () => {
    it('separates three alerts from each other and from the first panel', () => {
        const wrapper = settings({ unreadable: true, credentialsSet: false, production: false });
        const stack = wrapper.get('div.space-y-6').element;
        const group = wrapper.get('div.space-y-4');

        expect([...stack.children].map((child) => child.tagName)).toEqual(['DIV', 'SECTION', 'SECTION']);
        expect(stack.children[0]).toBe(group.element);
        expect(group.findAll('[role="alert"]')).toHaveLength(3);
    });

    it('keeps the spacing even with one alert, and adds no empty group with none', () => {
        const one = settings({ production: false });
        expect(one.get('div.space-y-4').findAll('[role="alert"]')).toHaveLength(1);
        expect([...one.get('div.space-y-6').element.children].map((child) => child.tagName)).toEqual(['DIV', 'SECTION', 'SECTION']);

        const none = settings();
        expect(none.findAll('div.space-y-4')).toHaveLength(0);
        expect([...none.get('div.space-y-6').element.children].map((child) => child.tagName)).toEqual(['SECTION', 'SECTION']);
    });

    it('says why the site is not production, and what to set where it may be the live one', () => {
        const alert = (overrides) => settings({ production: false, ...overrides }).get('[role="alert"]').text();
        const always = 'This site is not production: a silo set to Live runs as a dry run here.';

        expect(alert({ notProduction: '', productionFix: '' })).toBe(always);
        expect(alert({ notProduction: 'X is not set', productionFix: '' })).toBe(`${always} The reason: X is not set.`);
        expect(alert({ notProduction: 'X is not set', productionFix: 'Set X to a<b.' })).toBe(`${always} The reason: X is not set. Set X to a<b.`);
    });

    it('holds the silos table and the queue action in a card each', () => {
        const [silos, queue] = settings().findAll('section');

        expect(silos.get(':scope > div table').findAll('tbody tr')).toHaveLength(2);
        expect(queue.get(':scope > div button').text()).toBe('Queue a sync of everything');
    });

    it('says so, in the card, when no silo is configured', () => {
        expect(settings({ silos: [] }).get('section').get(':scope > div').text()).toBe('No silo is configured.');
    });

    it('sends only the changed modes, and disables the queue action while there are unsaved ones', async () => {
        const wrapper = settings();
        const queue = () => wrapper.findAll('section')[1].get('button');

        expect(queue().attributes('disabled')).toBeUndefined();

        await wrapper.get('select[aria-label="Mode of uams"]').setValue('live');

        expect(queue().attributes('disabled')).toBeDefined();

        await wrapper.findAll('button').find((button) => button.text() === 'Save modes')?.trigger('click');

        expect(visits.map((visit) => [visit.url, visit.data])).toEqual([['/save', { modes: { uams: 'live' } }]]);
    });
});
