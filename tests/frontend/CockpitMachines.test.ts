import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Machines from '@/pages/x-change/cockpit/Machines.vue';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');
    return {
        Head: { render: () => null },
        router: { post },
        useForm: (initial: Record<string, string>) => {
            const form = reactive({
                ...initial,
                processing: false,
                hasErrors: false,
                errors: {},
                reset: () => Object.assign(form, initial),
                clearErrors: () => {},
                post,
            });
            return form;
        },
    };
});
vi.mock('@/cockpit/layouts/CockpitLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const machine = {
    id: 7,
    device_id: '51142',
    environment: 'test',
    name: 'Lobby coffee machine',
    enabled: true,
    connection: 'ADB Coffee',
    disable_url: '/machines/7/disable',
    last_request: null,
};

describe('Cockpit Machines', () => {
    it('shows device state and QR request evidence separately', () => {
        const at = '2026-12-13T02:34:00+00:00';
        const wrapper = mount(Machines, { props: {
            store_url: '/machines',
            devices: [
                machine,
                { ...machine, id: 8, enabled: false, last_request: { at, status: 'Request rejected', order_reference: 'ORDER-1' } },
            ],
        } });
        const rows = wrapper.findAll('tbody tr');
        expect(rows[0].text()).toContain('Enabled');
        expect(rows[0].text()).toContain('No requests yet');
        expect(rows[1].text()).toContain('Disabled');
        expect(rows[1].text()).toContain('Request rejected');
        expect(rows[1].get('time').attributes('datetime')).toBe(at);
    });

    it('opens the add form with the sole active connection preselected', async () => {
        post.mockClear();
        const wrapper = mount(Machines, { props: { devices: [machine], store_url: '/machines' } });
        await wrapper.get('header button').trigger('click');
        expect(wrapper.get('select').element.value).toBe('device:7');
        await wrapper.get('input').setValue('NEW-MACHINE');
        await wrapper.get('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/machines', expect.any(Object));
    });

    it('explains how to proceed when no connection is available', () => {
        const wrapper = mount(Machines, { props: { devices: [], store_url: '/machines' } });
        expect(wrapper.get('header button').attributes()).toHaveProperty('disabled');
        expect(wrapper.text()).toContain('set up your first connection');
        expect(wrapper.text()).toContain('No devices yet');
    });

    it('offers a ready connection even when there are no devices', async () => {
        post.mockClear();
        const wrapper = mount(Machines, { props: {
            devices: [],
            store_url: '/machines',
            connection_store_url: '/machines/connections',
            connections: [{ id: 2, name: 'New connection', provider: 'jetinno', environment: 'test', ready: true, commission_url: null }],
        } });
        await wrapper.findAll('button').find(button => button.text() === 'Add device')!.trigger('click');
        expect(wrapper.get('select').element.value).toBe('connection:2');
        await wrapper.get('input').setValue('FIRST-DEVICE');
        await wrapper.get('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/machines', expect.any(Object));
    });

    it('opens connection setup and submits the connection form', async () => {
        post.mockClear();
        const wrapper = mount(Machines, { props: {
            devices: [], store_url: '/machines', connection_store_url: '/machines/connections',
        } });
        await wrapper.findAll('button').find(button => button.text() === 'Add connection')!.trigger('click');
        await wrapper.get('input').setValue('Coffee');
        await wrapper.get('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/machines/connections', expect.any(Object));
    });

    it('preselects the connection for replacement and confirms disable separately', async () => {
        post.mockClear();
        const wrapper = mount(Machines, { props: { devices: [machine], store_url: '/machines' } });
        await wrapper.findAll('button').find(button => button.text() === 'Replace')!.trigger('click');
        expect(wrapper.get('select').element.value).toBe('device:7');
        expect(wrapper.text()).toContain('one unpaid QR request');
        expect(post).not.toHaveBeenCalled();

        await wrapper.findAll('button').find(button => button.text() === 'Disable')!.trigger('click');
        expect(post).not.toHaveBeenCalled();
        await wrapper.findAll('button').find(button => button.text() === 'Confirm disable')!.trigger('click');
        expect(post).toHaveBeenCalledWith('/machines/7/disable', {}, expect.any(Object));
    });
});
