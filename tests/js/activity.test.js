// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import Activity from '../../resources/js/pages/Activity.vue';

const activity = (overrides = {}) =>
    mount(Activity, {
        props: { unreadable: false, recent: [], attention: [], orphans: [], orphansUnreadable: false, actions: [], silos: [], action: '', silo: '', url: '/activity', settingsUrl: '/settings', ...overrides },
    });

describe('the sync log screen', () => {
    it('holds the table or empty message of each panel in a card', () => {
        const panels = activity().findAll('section');

        expect(panels.map((panel) => panel.get('h2').text())).toEqual(['Orphaned listings', 'Needs attention', 'Recent activity']);

        for (const panel of panels) {
            // The panel's own children are the heading, its explanation and the one card
            expect(panel.findAll(':scope > div')).toHaveLength(1);
        }

        expect(panels.map((panel) => panel.text())).toEqual([
            expect.stringContaining('No orphaned listings.'),
            expect.stringContaining('Nothing needs attention.'),
            expect.stringContaining('Nothing logged.'),
        ]);
    });

    it('holds a table in the card when there are rows', () => {
        const row = { time: '2026-12-01 10:00', store_code: 'west', silo: 'uams', mode: 'live', action: 'created', reason: 'New' };
        const panels = activity({ recent: [row], attention: [row] }).findAll('section');

        expect(panels[1].get(':scope > div table')).toBeTruthy();
        expect(panels[2].get(':scope > div table')).toBeTruthy();
    });

    it('separates the filters, the alerts and the panels evenly', () => {
        const wrapper = activity({ unreadable: true, orphansUnreadable: true });
        const stack = wrapper.get('div.space-y-6').element;

        // The filters, the group of alerts, then the three panels
        expect([...stack.children].map((child) => child.tagName)).toEqual(['DIV', 'DIV', 'SECTION', 'SECTION', 'SECTION']);
        expect(wrapper.get('div.space-y-4').findAll('[role="alert"]')).toHaveLength(2);
    });

    it('adds no empty group of alerts when no alert shows', () => {
        expect(activity().findAll('div.space-y-4')).toHaveLength(0);
        expect([...activity().get('div.space-y-6').element.children].map((child) => child.tagName)).toEqual(['DIV', 'SECTION', 'SECTION', 'SECTION']);
    });

    it('filters by action and by silo as before', async () => {
        const wrapper = activity({ actions: ['created'], silos: ['uams'] });
        const { visits } = await import('./stubs/inertia.js');
        visits.length = 0;

        await wrapper.get('select[aria-label="Action"]').setValue('created');
        await wrapper.get('select[aria-label="Silo"]').setValue('uams');

        expect(visits.map((visit) => visit.query)).toEqual([{ action: 'created', silo: '' }, { action: '', silo: 'uams' }]);
    });
});
