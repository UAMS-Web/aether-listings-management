// @vitest-environment jsdom
// cspell:ignore labelledby (the ARIA attribute `aria-labelledby`, a name that cannot be reworded)
import { mount } from '@vue/test-utils';
import axe from 'axe-core';
import { beforeEach, describe, expect, it } from 'vitest';
import Performance from '../../resources/js/pages/Performance.vue';
import { visits } from './stubs/inertia.js';

const day = (date, value) => ({ date, value });

const measure = (overrides = {}) => ({
    key: 'search_impressions',
    label: 'Search impressions',
    description: 'Times a listing appeared in search.',
    total: 12,
    previousTotal: 6,
    series: [day('2026-11-01', 5), day('2026-11-02', 7), day('2026-11-03', null)],
    previous: [day('2026-10-29', 2), day('2026-10-30', 4), day('2026-10-31', 0)],
    ...overrides,
});

const coverage = (overrides = {}) => ({ current: { complete: true }, previous: { complete: true }, comparable: true, summary: ['This period (2026-11-01 to 2026-11-03): every one of the 2 listings has every settled day.'], ...overrides });

const report = (overrides = {}) => ({
    coverage: coverage(),
    from: '2026-11-01',
    to: '2026-11-03',
    finalThrough: '2026-11-02',
    listings: 2,
    unread: 0,
    combined: true,
    measureColumns: [{ key: 'search_impressions', label: 'Search impressions' }],
    owners: [{ id: 'north', label: 'North Health', listings: 2, totals: { search_impressions: 12 } }],
    options: { owners: [{ value: 'north', label: 'North Health' }], clinics: [{ value: 'c1', label: 'West Clinic' }], providers: [{ value: 'p1', label: 'Ann' }], serviceLines: [{ value: 's1', label: 'Cardiology' }] },
    measures: [measure()],
    clinics: [{ id: 'c1', label: 'West Clinic', listings: 2, totals: { search_impressions: 12 } }],
    serviceLines: [],
    locations: [{ id: 'l1', label: 'West Clinic listing', listings: 1, totals: { search_impressions: null } }],
    ...overrides,
});

const filters = (overrides = {}) => ({ from: '2026-11-01', to: '2026-11-03', compare: true, clinic: '', provider: '', service_line: '', type: '', owner: '', ...overrides });

const page = (props = {}) =>
    mount(Performance, {
        props: { unconfigured: false, report: report(), filters: filters(), noServiceLine: false, url: '/cp/listings-management/performance', exportUrl: '/cp/listings-management/performance/export?from=2026-11-01', lagDays: 3, ...props },
        attachTo: document.body,
    });

beforeEach(() => {
    visits.length = 0;
    document.body.innerHTML = '';
});

describe('the statistics page', () => {
    it('gives each chart a title, a caption and a table of days', () => {
        const wrapper = page();

        expect(wrapper.get('svg[role="img"]').attributes('aria-labelledby')).toBe('chart-search_impressions-title');
        expect(wrapper.get('#chart-search_impressions-title').text()).toContain('Search impressions per day, 2026-11-01 to 2026-11-03');
        expect(wrapper.get('figcaption').text()).toContain('Dashed line: the previous period.');

        const rows = wrapper.get('details table tbody').findAll('tr');
        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('2026-11-01');
    });

    it('marks a day that is not final and never draws it as zero', () => {
        const wrapper = page();
        const rows = wrapper.get('details table tbody').findAll('tr');

        expect(rows[2].text()).toContain('Not final');
        expect(rows[2].text()).not.toMatch(/\b0\b/);

        // Two final days make one run of two points, and the open day adds none
        const solid = wrapper.findAll('polyline').filter((line) => line.attributes('stroke-dasharray') === undefined);
        expect(solid).toHaveLength(1);
        expect(solid[0].attributes('points').split(' ')).toHaveLength(2);
    });

    it('draws a lone final day as a point, and a known zero as a value', () => {
        const wrapper = page({ report: report({ measures: [measure({ total: 0, previousTotal: null, series: [day('2026-11-01', 0), day('2026-11-02', null), day('2026-11-03', null)], previous: [] })] }) });

        expect(wrapper.findAll('circle')).toHaveLength(1);
        expect(wrapper.get('details table tbody tr').text()).toContain('0');
        expect(wrapper.get('figure p').text()).not.toContain('previous period');
    });

    it('says how the total changed from the previous period', () => {
        expect(page().get('figure p').text()).toContain('Up 100% from the previous period');
    });

    it('says how fully the listings are covered', () => {
        expect(page().text()).toContain('every one of the 2 listings has every settled day.');
    });

    it('withholds the change from the previous period when the periods are not both covered', () => {
        const wrapper = page({ report: report({ coverage: coverage({ comparable: false, summary: ['The change from the previous period is not shown, because the two periods are not both covered in full.'] }) }) });

        expect(wrapper.get('figure p').text()).not.toContain('Up 100%');
        expect(wrapper.get('figure p').text()).toContain('Not compared, because the two periods are not both covered in full');
        expect(wrapper.text()).toContain('The change from the previous period is not shown');
    });

    it('requests the same page with a changed date, keeping the other filters', () => {
        const wrapper = page({ filters: filters({ clinic: 'c1' }) });

        wrapper.get('input[type="date"]').setValue('2026-11-02');

        expect(visits).toEqual([{ url: '/cp/listings-management/performance', query: { from: '2026-11-02', to: '2026-11-03', compare: '1', clinic: 'c1' }, options: { preserveScroll: true } }]);
    });

    it('drops a filter set back to its every option, and carries the compare switch as 0 or 1', () => {
        const wrapper = page({ filters: filters({ clinic: 'c1' }) });

        wrapper.get('select[aria-label="Clinic"]').setValue('*');
        wrapper.get('input[type="checkbox"]').setValue(false);

        expect(visits[0].query).not.toHaveProperty('clinic');
        expect(visits[1].query.compare).toBe('0');
    });

    it('states the limit on the export beside the export link, and only with the link', () => {
        const limit = page().get('[data-export-limit]').text();

        expect(limit).toContain('authorized UAMS staff');
        expect(limit).toContain('internal use');
        expect(limit).toContain('outside UAMS');
        expect(page({ exportUrl: null }).find('[data-export-limit]').exists()).toBe(false);
    });

    it('offers the export only when a link is given, and an unscoped site only the alert', () => {
        expect(page({ exportUrl: null }).findAll('a')).toHaveLength(0);
        expect(page().get('a').attributes('href')).toContain('/export');

        const unscoped = page({ unconfigured: true, report: null });
        expect(unscoped.get('[role="alert"]').text()).toContain('only super users');
        expect(unscoped.find('form').exists()).toBe(false);
    });

    it('draws no chart and says so where the listings belong to more than one owner', () => {
        const wrapper = page({
            report: report({
                combined: false,
                measures: [],
                owners: [
                    { id: 'north', label: 'North Health', listings: 1, totals: { search_impressions: 7 } },
                    { id: 'south', label: 'South Health', listings: 1, totals: { search_impressions: 300 } },
                ],
                options: { owners: [{ value: 'north', label: 'North Health' }, { value: 'south', label: 'South Health' }], clinics: [], providers: [], serviceLines: [] },
            }),
        });

        expect(wrapper.find('svg').exists()).toBe(false);
        expect(wrapper.get('[role="alert"]').text()).toContain('more than one owner, so no figure adds them together');
        expect(wrapper.text()).toContain('By owner');
        expect(wrapper.text()).toContain('North Health');
        expect(wrapper.text()).toContain('South Health');
        // Never the 307 the two owners add up to
        expect(wrapper.text()).not.toContain('307');
        expect(wrapper.find('[aria-label="Owner"]').exists()).toBe(true);
    });

    it('offers an owner choice only where there is more than one, and requests it', () => {
        expect(page().find('[aria-label="Owner"]').exists()).toBe(false);
        expect(page().text()).toContain('all belong to one owner');
    });

    it('says when no listing matches a roll-up', () => {
        expect(page().text()).toContain('No listings match.');
    });

    it('passes an automated accessibility check', async () => {
        page();

        const result = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });

        expect(result.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`)).toEqual([]);
    });

    it('has an accessibility check that can fail: an image without a text alternative is reported', async () => {
        document.body.innerHTML = '<main><img src="x.png"></main>';

        const result = await axe.run(document.body, { rules: { region: { enabled: false } } });

        expect(result.violations.map((violation) => violation.id)).toContain('image-alt');
    });
});
