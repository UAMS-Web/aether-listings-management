// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import axe from 'axe-core';
import { beforeEach, describe, expect, it } from 'vitest';
import ReviewHistory from '../../resources/js/pages/ReviewHistory.vue';
import { visits } from './stubs/inertia.js';

const step = (to, extra = {}) => ({ from: null, to, by: 'Ann', at: '2026-03-20 10:00', comment: 'Thank you', version: null, ...extra });

const closed = (overrides = {}) => ({
    location: 'locations/2',
    reviewId: 'r1',
    listings: ['West Clinic'],
    steps: [step('draft', { version: 1 }), step('removed', { by: null, comment: null })],
    ...overrides,
});

const page = (props = {}) =>
    mount(ReviewHistory, {
        props: {
            unconfigured: false,
            list: { rows: [closed()], total: 1, page: 1, pages: 1 },
            url: '/reviews/history',
            reviewsUrl: '/reviews',
            ...props,
        },
        attachTo: document.body,
    });

const button = (wrapper, text) => wrapper.findAll('button').find((found) => found.text() === text);

beforeEach(() => {
    visits.length = 0;
    document.body.innerHTML = '';
});

describe('the reply history of deleted reviews', () => {
    it('lists each review by its listing with its steps in order, and the reason it closed', () => {
        const steps = page().findAll('[data-closed-review] li');

        expect(page().get('[data-closed-review] h2').text()).toBe('West Clinic');
        expect(steps.map((found) => found.text())).toEqual(['Saved as a draft (version 1) by Ann on 2026-03-20 10:00 UTC.Thank you', 'Closed when Google removed the review on 2026-03-20 10:00 UTC.']);
    });

    it('names a review with no listing by its location', () => {
        expect(page({ list: { rows: [closed({ listings: [] })], total: 1, page: 1, pages: 1 } }).get('[data-closed-review] h2').text()).toBe('locations/2');
    });

    it('shows reply text as text', () => {
        const wrapper = page({ list: { rows: [closed({ steps: [step('draft', { comment: '<b>bold</b>' })] })], total: 1, page: 1, pages: 1 } });

        expect(wrapper.find('b').exists()).toBe(false);
        expect(wrapper.get('[data-closed-review] li').text()).toContain('<b>bold</b>');
    });

    it('says when there is nothing to show, and says why for a site with no scoping', () => {
        expect(page({ list: { rows: [], total: 0, page: 1, pages: 1 } }).text()).toContain('No reply history of a deleted review is kept that you may see.');
        expect(page({ unconfigured: true, list: null }).get('[role="alert"]').text()).toContain('only super users can see reviews');
    });

    it('moves between pages', async () => {
        const wrapper = page({ list: { rows: [closed()], total: 30, page: 1, pages: 2 } });

        await button(wrapper, 'Next page').trigger('click');

        expect(visits).toEqual([{ url: '/reviews/history', query: { page: 2 }, options: { preserveScroll: true, preserveState: true } }]);
    });

    it('links back to the reviews', () => {
        expect(page().get('a').attributes('href')).toBe('/reviews');
    });

    it('has no accessibility violations', async () => {
        const wrapper = page();
        const results = await axe.run(wrapper.element.parentElement, { rules: { region: { enabled: false } } });

        expect(results.violations).toEqual([]);
    });
});
