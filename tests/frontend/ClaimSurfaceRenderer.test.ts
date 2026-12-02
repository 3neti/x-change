import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ClaimSurfaceRenderer from '../../resources/js/components/x-change/ClaimSurfaceRenderer.vue';

vi.mock('@/components/x-change/IssuerClaimReviewPanel.vue', () => ({
    default: {
        props: ['headline', 'description', 'outcomePanel', 'requirementItems', 'claimExperience', 'workflowAttention', 'payoutRoute', 'actions'],
        template: '<div data-testid="issuer-claim-review-panel-stub">{{ headline }} {{ claimExperience ? "has-experience" : "" }} {{ workflowAttention?.label }}</div>',
    },
}));

vi.mock('@/components/x-change/ClaimExperienceSummary.vue', () => ({
    default: {
        props: ['message', 'splash', 'redirect', 'ogMeta'],
        template: '<div data-testid="claim-experience-summary-stub">Claim Experience</div>',
    },
}));

vi.mock('@/components/x-change/PayCodeOutcomePanel.vue', () => ({
    default: {
        props: ['statusKey', 'statusLabel', 'code', 'formattedAmount', 'redeemedAt', 'payoutStatus'],
        template: '<div data-testid="pay-code-outcome-panel-stub">{{ statusLabel }}</div>',
    },
}));

vi.mock('@/components/x-change/PaidClaimArtworkViewer.vue', () => ({
    default: {
        props: ['stampUrl', 'artworkUrl'],
        template: '<div data-testid="paid-claim-artwork-viewer-stub" :data-stamp-url="stampUrl" :data-artwork-url="artworkUrl" />',
    },
}));

describe('ClaimSurfaceRenderer', () => {
    it('renders nothing when no surface is provided', () => {
        const wrapper = mount(ClaimSurfaceRenderer, { props: { surface: null } });

        expect(wrapper.find('[data-testid="issuer-claim-review-panel-stub"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="claim-surface-outcome"]').exists()).toBe(false);
    });

    it('renders nothing for a non-terminal public preview surface, deferring to the widget-owned preview flow', () => {
        const wrapper = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'public_preview',
                    headline: 'Ready to claim',
                    state: { terminal: false },
                    components: [{ type: 'xray_preview', props: {} }],
                    actions: [],
                },
            },
        });

        expect(wrapper.find('[data-testid="issuer-claim-review-panel-stub"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="claim-surface-outcome"]').exists()).toBe(false);
    });

    it('renders the calm outcome panel for a terminal public preview surface', () => {
        const wrapper = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'public_preview',
                    headline: 'Already claimed',
                    description: 'This Pay Code has already been fully claimed.',
                    state: { terminal: true },
                    components: [
                        { type: 'outcome_panel', props: { status_key: 'redeemed', status_label: 'Already claimed' } },
                        { type: 'claim_experience_summary', props: { message: { content: 'Thanks' } } },
                    ],
                    actions: [],
                },
            },
        });

        expect(wrapper.find('[data-testid="claim-surface-outcome"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Already claimed');
        expect(wrapper.find('[data-testid="pay-code-outcome-panel-stub"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="claim-experience-summary-stub"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="issuer-claim-review-panel-stub"]').exists()).toBe(false);
    });

    it('replaces the outcome card with the paid artwork viewer when the server approves it', () => {
        const wrapper = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'public_preview',
                    headline: 'Paid',
                    description: 'This Pay Code has been paid.',
                    state: { terminal: true },
                    components: [
                        { type: 'outcome_panel', props: { status_key: 'paid', status_label: 'Paid' } },
                        {
                            type: 'paid_claim_artwork',
                            props: {
                                stamp_url: '/x/claim/CWVM/share-card/current.png',
                                artwork_url: '/x/claim/CWVM/stamp-artwork/'.concat('a'.repeat(64), '.png'),
                            },
                        },
                    ],
                    actions: [],
                },
            },
        });

        const artwork = wrapper.get('[data-testid="paid-claim-artwork-viewer-stub"]');

        expect(artwork.attributes('data-stamp-url')).toContain('/share-card/');
        expect(artwork.attributes('data-artwork-url')).toContain('/stamp-artwork/');
        expect(wrapper.find('[data-testid="pay-code-outcome-panel-stub"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Paid');
    });

    it('renders the issuer console for an issuer_console surface, regardless of terminal state', () => {
        const wrapper = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'issuer_console',
                    headline: 'Your Pay Code was claimed',
                    state: { terminal: false },
                    components: [
                        { type: 'claim_requirement_summary', props: { items: [] } },
                        { type: 'claim_experience_summary', props: { message: { content: 'Thanks' } } },
                    ],
                    actions: [{ key: 'open_pay_code', label: 'Open Pay Code', href: '/x/pay-codes/ABC123' }],
                },
            },
        });

        expect(wrapper.find('[data-testid="issuer-claim-review-panel-stub"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('has-experience');
        expect(wrapper.find('[data-testid="claim-surface-outcome"]').exists()).toBe(false);
    });

    it('renders authoritative workflow attention on terminal and issuer audit surfaces', () => {
        const attention = {
            type: 'claim_workflow_attention',
            props: {
                key: 'unsupported_claim_journey',
                label: 'Claim journey needs attention',
                message: 'Contact the issuer before continuing.',
            },
        };
        const terminal = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'public_preview',
                    headline: 'Already claimed',
                    state: { terminal: true },
                    components: [
                        { type: 'outcome_panel', props: { status_key: 'redeemed', status_label: 'Already claimed' } },
                        attention,
                    ],
                    actions: [],
                },
            },
        });
        const issuer = mount(ClaimSurfaceRenderer, {
            props: {
                surface: {
                    visibility: 'issuer_console',
                    headline: 'Your Pay Code was claimed',
                    state: { terminal: true },
                    components: [attention],
                    actions: [],
                },
            },
        });

        expect(terminal.get('[data-testid="claim-workflow-attention"]').text())
            .toContain('Claim journey needs attention');
        expect(terminal.text()).toContain('Contact the issuer before continuing.');
        expect(issuer.text()).toContain('Claim journey needs attention');
    });
});
