import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaidClaimArtworkViewer from '../../resources/js/components/x-change/PaidClaimArtworkViewer.vue';

const stampUrl = '/x/claim/CWVM/share-card/current.png';
const artworkUrl = '/x/claim/CWVM/stamp-artwork/'.concat('a'.repeat(64), '.png');

describe('PaidClaimArtworkViewer', () => {
    it('opens a static-artwork-only dialog and lets the visitor close it', async () => {
        const wrapper = mount(PaidClaimArtworkViewer, {
            props: { stampUrl, artworkUrl },
        });

        expect(wrapper.get('[data-testid="paid-claim-artwork-trigger"] img').attributes('src')).toBe(stampUrl);
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);

        await wrapper.get('[data-testid="paid-claim-artwork-trigger"]').trigger('click');

        const dialog = wrapper.get('[role="dialog"]');
        expect(dialog.get('[data-testid="paid-claim-artwork-image"]').attributes('src')).toBe(artworkUrl);
        expect(dialog.text()).not.toContain('CWVM');
        expect(dialog.text()).not.toContain('Pay Code');
        expect(dialog.text()).not.toContain('NetBank');
        expect(dialog.find('canvas').exists()).toBe(false);
        expect(dialog.findAll('img')).toHaveLength(1);

        await wrapper.getComponent({ name: 'Dialog' }).vm.$emit('update:open', false);

        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);

        await wrapper.get('[data-testid="paid-claim-artwork-trigger"]').trigger('click');
        await wrapper.get('[data-testid="paid-claim-artwork-close"]').trigger('click');

        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });
});
