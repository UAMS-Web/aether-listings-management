// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ListingSyncWidget from '../../resources/js/components/ListingSyncWidget.vue';

const widget = (productionFix) =>
    mount(ListingSyncWidget, {
        props: {
            status: { state: 'dry-run', label: 'Dry run', detail: 'X is not set' },
            productionFix,
            quota: { today: 0, budget: 5, resets: 'soon', days: [] },
            queue: null,
            outcomes: {},
            unreadable: false,
            settingsUrl: '/settings',
            logUrl: '/log',
        },
    });

describe('the listing sync widget', () => {
    it('says what to set, as text, only where there is something to set', () => {
        expect(widget('Set X to a<b.').text()).toContain('Set X to a<b.');
        expect(widget('').findAll('p')).toHaveLength(widget('Set X.').findAll('p').length - 1);
    });
});
