import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Machines from '../../../resources/js/pages/x-change/cockpit/Machines.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
}));

vi.mock('@/cockpit/layouts/CockpitLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

describe('Cockpit Machines', () => {
    it('shows a registered device and its last QR request without a product form', () => {
        const wrapper = mount(Machines, {
            props: {
                store_url: '/machines',
                devices: [{
                    id: 1,
                    device_id: 'DEVICE1',
                    environment: 'test',
                    name: 'Counter',
                    enabled: true,
                    connection: 'Approved connection',
                    disable_url: '/machines/1/disable',
                    last_request: { at: '2026-12-12T00:00:00Z', order_reference: 'ORDER1', status: 'Request rejected' },
                }],
            },
        });

        expect(wrapper.get('header button').text()).toBe('Add device');
        expect(wrapper.get('summary').text()).toBe('Manage');
        expect(wrapper.get('tbody tr').text()).toContain('Request rejected');
        expect(wrapper.get('tbody tr').text()).toContain('ORDER1');
        expect(wrapper.text()).not.toContain('Product');
    });
});
