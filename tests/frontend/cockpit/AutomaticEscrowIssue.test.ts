import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AutomaticEscrow from '../../../resources/js/cockpit/components/CockpitAutomaticEscrowIssue.vue';

const props = { url: '/x/cockpit/quick-generate/automatic-escrow/issue', csrf: () => ({}), progress: null };
const reply = (body: unknown) => ({ ok: true, json: async () => body });
afterEach(() => { sessionStorage.clear(); vi.unstubAllGlobals(); });

it('quotes the total before issue and reuses the same order after losing the response and refreshing', async () => {
  const fetch = vi.fn().mockResolvedValueOnce(reply({ principal_minor: 3500, fee_minor: 950 }))
    .mockRejectedValueOnce(new Error('lost response'))
    .mockResolvedValueOnce(reply({ reference: 'rsv-fixture', status_url: '/status', status: 'processing' }));
  vi.stubGlobal('fetch', fetch);
  const first = mount(AutomaticEscrow, { props });
  await first.get('input').setValue('35');
  await first.get('button').trigger('click');
  await flushPromises();
  expect(first.text()).toContain('44.50');
  expect(first.get('button').text()).toBe('Issue Pay Code');
  await first.get('button').trigger('click');
  await flushPromises();
  first.unmount();
  const second = mount(AutomaticEscrow, { props });
  await flushPromises();
  expect(second.get('input').attributes('disabled')).toBeDefined();
  await second.get('button').trigger('click');
  await flushPromises();
  const payload = JSON.parse(fetch.mock.calls[1][1].body);
  expect(payload).toMatchObject({ principal_minor: 3500, fee_minor: 950 });
  expect(payload.order).toBeTruthy();
  expect(fetch.mock.calls[2][1].body).toBe(fetch.mock.calls[1][1].body);
  expect(second.emitted('track')).toHaveLength(1);
  second.unmount();
});

it.each([
  ['order_terms_conflict', 'This order already has different terms. Contact support with the order reference before issuing again.'],
  ['status_unavailable', 'Issuance could not be confirmed. Check this same request again.'],
])('distinguishes %s on HTTP 409 and retains the original order', async (code, expected) => {
  const fetch = vi.fn().mockResolvedValueOnce(reply({ principal_minor: 3500, fee_minor: 950 }))
    .mockResolvedValueOnce({ ok: false, status: 409, json: async () => ({ code, message: 'This order already has different terms. Contact support with the order reference before issuing again.' }) });
  vi.stubGlobal('fetch', fetch);
  const wrapper = mount(AutomaticEscrow, { props });
  await wrapper.get('input').setValue('35');
  await wrapper.get('button').trigger('click');
  await flushPromises();
  await wrapper.get('button').trigger('click');
  await flushPromises();
  const order = JSON.parse(fetch.mock.calls[1][1].body).order;
  expect(wrapper.get('[role="alert"]').text()).toContain(expected);
  if (code === 'order_terms_conflict') expect(wrapper.get('[role="alert"]').text()).toContain(order);
  expect(JSON.parse(sessionStorage.getItem('quick-generate:automatic-escrow:' + props.url)!).order).toBe(order);
  expect(fetch).toHaveBeenCalledTimes(2);
  expect(wrapper.emitted('track')).toBeUndefined();
  wrapper.unmount();
});
