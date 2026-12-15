// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import Landing from '../../resources/js/pages/Landing.vue';

const screens = [
    { title: 'Listings Sync', description: 'Choose how each silo syncs.', url: '/cp/listings-management/settings', icon: 'sync' },
    { title: 'Listings Reviews', description: 'Reply to reviews.', url: '/cp/listings-management/reviews', icon: 'mail' },
];

describe('the landing screen', () => {
    it('names the item as the navigation does', () => {
        const wrapper = mount(Landing, { props: { screens } });

        expect(wrapper.get('h1').text()).toBe('Listings Management');
    });

    it('lists each screen it is given in one panel, with its icon, title, description and link', () => {
        const wrapper = mount(Landing, { props: { screens } });
        const links = wrapper.findAll('section a');

        expect(wrapper.findAll('section')).toHaveLength(1);
        expect(links.map((link) => link.attributes('href'))).toEqual(['/cp/listings-management/settings', '/cp/listings-management/reviews']);
        expect(links.map((link) => link.get('svg').attributes('data-icon'))).toEqual(['sync', 'mail']);
        expect(links.map((link) => link.get('h2').text())).toEqual(['Listings Sync', 'Listings Reviews']);
        expect(links.map((link) => link.get('p').text())).toEqual(['Choose how each silo syncs.', 'Reply to reviews.']);
    });

    it('lists nothing it is not given', () => {
        expect(mount(Landing, { props: { screens: [] } }).findAll('a')).toEqual([]);
    });
});
