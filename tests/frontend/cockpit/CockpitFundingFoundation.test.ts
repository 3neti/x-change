import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { useEcho } from '@laravel/echo-vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import Funding from '../../../resources/js/cockpit/pages/Funding.vue';

const {
    echoCallback,
    workflowEchoCallback,
    routerPostMock,
    routerReloadMock,
    usePollMock,
} = vi.hoisted(() => ({
    echoCallback: {
        current: null as null | ((payload: Record<string, string>) => void),
    },
    workflowEchoCallback: {
        current: null as null | ((payload: Record<string, string>) => void),
    },
    routerPostMock: vi.fn(),
    routerReloadMock: vi.fn(),
    usePollMock: vi.fn(() => ({
        start: vi.fn(),
        stop: vi.fn(),
    })),
}));

vi.mock('@laravel/echo-vue', () => ({
    useEcho: vi.fn(
        (
            _channel: string,
            _event: string,
            callback: (payload: Record<string, string>) => void,
        ) => {
            if (_event === '.FundingRequestChanged') {
                workflowEchoCallback.current = callback;
            } else {
                echoCallback.current = callback;
            }

            return {
                leaveChannel: vi.fn(),
                leave: vi.fn(),
                stopListening: vi.fn(),
                listen: vi.fn(),
                channel: vi.fn(),
            };
        },
    ),
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/vue3')>();

    return {
        ...actual,
        router: {
            ...actual.router,
            post: routerPostMock,
            reload: routerReloadMock,
        },
        usePoll: usePollMock,
    };
});

const fundingReadModel = {
    schema: 'x-change.cockpit.funding-read-model.v1',
    status: 'available',
    authorized: true,
    read_only: true,
    summary: {
        awaiting_funds: 1,
        settled_funding: '₱24,950.00',
        open_suspense: 1,
        recovery_outstanding: '₱200.00',
    },
    providers: [
        {
            code: 'netbank',
            label: 'NetBank',
            status: 'available',
            authoritative_verification: true,
            destination_mode: 'shared',
            destination_status: 'platform_managed',
            destination_reference: 'Platform-managed',
        },
        {
            code: 'paynamics_constellation',
            label: 'Paynamics',
            status: 'available',
            authoritative_verification: true,
            destination_mode: 'shared',
            destination_status: 'platform_managed',
            destination_reference: 'Platform-managed',
        },
    ],
    intents: [
        {
            reference: '01J-FUNDING-1',
            provider: 'netbank',
            amount: '₱250.00',
            currency: 'PHP',
            status: 'awaiting_funds',
            can_check_provider: true,
            can_reopen_instructions: true,
            verification_status: 'awaiting_funds',
            last_checked_at: null,
            created_at: '2026-07-23T08:00:00+08:00',
        },
    ],
    suspense_cases: [
        {
            reference: '01J-SUSPENSE-1',
            provider: 'netbank',
            reason: 'amount_mismatch',
            status: 'open',
            pending_approval: false,
            pending_action: null,
            allowed_actions: ['match_verified_observation'],
        },
    ],
    approval_queue: [
        {
            reference: '01J-APPROVAL-1',
            case_reference: '01J-SUSPENSE-2',
            provider: 'netbank',
            reason: 'verified_posting_interrupted',
            action: 'compensate_verified_posting',
            status: 'pending_approval',
            requested_at: '2026-07-23T08:05:00+08:00',
            requested_by_self: false,
            can_approve: true,
            amount_input_allowed: false,
            evidence_input_allowed: false,
        },
    ],
    recovery_holds: [
        {
            reference: '01J-RECOVERY-1',
            status: 'open',
            hold_status: 'active',
            outstanding: '₱200.00',
            currency: 'PHP',
        },
    ],
    treasury_positions: [
        {
            provider: 'netbank',
            currency: 'PHP',
            status: 'active',
            recognized: '₱24,950.00',
            has_treasury_facts: true,
        },
    ],
    treasury_portfolio: {
        schema: 'x-change.cockpit.funding-treasury-portfolio.v1',
        status: 'available',
        read_only: true,
        provider_calls: false,
        currency: 'PHP',
        vocabulary: {},
        totals: {
            client_funds_minor: 2_000_000,
            client_funds: '₱20,000.00',
            pay_code_reserve_minor: 495_000,
            pay_code_reserve: '₱4,950.00',
            account_position_minor: 2_495_000,
            account_position: '₱24,950.00',
            provider_inventory_minor: 2_495_000,
            provider_inventory: '₱24,950.00',
            issuance_capacity_minor: 1_505_000,
            issuance_capacity: '₱15,050.00',
        },
        connections: [
            {
                provider: 'netbank',
                provider_label: 'NetBank',
                mode: 'live',
                currency: 'PHP',
                status: 'active',
                client_funds_minor: 2_000_000,
                client_funds: '₱20,000.00',
                pay_code_reserve_minor: 495_000,
                pay_code_reserve: '₱4,950.00',
                account_position_minor: 2_495_000,
                account_position: '₱24,950.00',
                provider_inventory_minor: 2_495_000,
                provider_inventory: '₱24,950.00',
                provider_liquidity_minor: 3_000_000,
                provider_liquidity: '₱30,000.00',
                provider_liquidity_status: 'cached',
                provider_liquidity_is_stale: false,
                provider_liquidity_checked_at: '2026-07-24T09:00:00+08:00',
                issuance_capacity_minor: 1_505_000,
                issuance_capacity: '₱15,050.00',
                inventory_matches_positions: true,
                control_status: 'reconciled',
                provider_calls: false,
            },
            {
                provider: 'paynamics_constellation',
                provider_label: 'Paynamics',
                mode: 'disabled',
                currency: 'PHP',
                status: 'disabled',
                client_funds_minor: 0,
                client_funds: '₱0.00',
                pay_code_reserve_minor: 0,
                pay_code_reserve: '₱0.00',
                account_position_minor: 0,
                account_position: '₱0.00',
                provider_inventory_minor: null,
                provider_inventory: null,
                provider_liquidity_minor: null,
                provider_liquidity: null,
                provider_liquidity_status: 'disabled',
                provider_liquidity_is_stale: true,
                provider_liquidity_checked_at: null,
                issuance_capacity_minor: null,
                issuance_capacity: null,
                inventory_matches_positions: null,
                control_status: 'not_registered',
                provider_calls: false,
            },
        ],
        accounting_boundary: {
            provider_outflow: 'provider_principal_only',
            sender_system_charge: 'deferred_accounting_wave',
            provider_liquidity_source: 'cached_projection_only',
        },
        redactions: {
            raw_evidence_exposed: false,
        },
    },
    controls: {
        funding_intent_required: true,
        manual_balance_adjustment_enabled: false,
        can_view_treasury_controls: true,
        can_refresh_provider_liquidity: true,
        can_manage_treasury_reconciliation: true,
    },
    redactions: {
        payloads: 'funding-operations-summary-only',
    },
};

const cockpitHeaderReadModel = {
    schema: 'x-change.cockpit.header-read-model.v2',
    status: 'available',
    authorized: true,
    read_only: true,
    balances: [
        {
            key: 'internal',
            label: 'Client Funds',
            value: '₱20,000.00',
            helper: 'Recognized client funds.',
            tone: 'healthy' as const,
        },
        {
            key: 'outstanding',
            label: 'Outstanding Pay Codes',
            value: '₱4,950.00',
            helper: 'Active Pay Code obligations.',
            tone: 'warning' as const,
        },
    ],
};

const fundingSimulation = {
    enabled: true,
    mode: 'rollback-only' as const,
    provider_calls: false as const,
    balance_changes: false as const,
    amount: '₱25.00',
    mobile_ready: true,
    qr_code: 'data:image/png;base64,AA==',
};

const fundingSimulationResult = {
    schema: 'x-change.lifecycle.qrph-funding-simulation.v1',
    scenario: 'qrph_funding_existing_mobile_demo',
    label: 'QR Ph Funding Existing Mobile',
    mode: 'qrph_funding_simulation',
    success: true,
    message: 'Rollback-only QR Ph funding lifecycle completed.',
    rollback_completed: true,
    simulation: {
        rollback_only: true,
        provider_calls: 0,
        simulated_provider_ledger: true,
        signed_webhook: true,
        authoritative_verification: true,
        persisted: false,
    },
    balance: {
        before_minor: 1_000_000,
        after_minor: 1_002_500,
        credited_minor: 2_500,
        after_replay_minor: 1_002_500,
    },
    steps: [
        {
            key: 'verified_mobile_resolved',
            label: 'Verified mobile resolves the intended Account',
            outcome: 'ready',
            facts: [
                {
                    label: 'Settlement authority',
                    value: 'Provider evidence only',
                },
            ],
        },
        {
            key: 'identical_replay_noop',
            label: 'Identical callback replay is a no-op',
            outcome: 'protected',
            facts: [{ label: 'Second credit', value: 'No' }],
        },
    ],
};

const standingFundingAvailability = {
    enabled: true,
    available: true,
    status: 'available',
    provider: 'netbank' as const,
    exists: false,
    address_scheme: 'netbank-mobile-v1',
    scheme_label: 'Verified mobile suffix',
    scheme_warning:
        'Development-friendly but easier to correlate; production rejects this scheme.',
    production_safe: false,
    purpose: 'account_funding' as const,
    recognition_mode: 'supervised' as const,
    address_status: null,
    temporary: false as const,
    provider_calls: true as const,
    funding_intent_created: false as const,
    automatic_credit_enabled: false as const,
    minimum_amount_minor: 100,
    maximum_amount_minor: 5_000_000,
    daily_limit_minor: 10_000_000,
};

const standingFundingAddress = {
    reference: '01J-STANDING-1',
    provider: 'netbank',
    funding_address: '915001234567890123456',
    masked_funding_address: '•••• 123456',
    purpose: 'account_funding',
    recognition_mode: 'supervised',
    status: 'active',
    currency: 'PHP',
    institution: 'NetBank',
    merchant_name: 'X Change',
    qr_code: 'data:image/png;base64,REUSABLE',
    qr_mode: 'static',
    transaction_type: 'p2m',
    embedded_amount: false,
    provider_generated: true,
    temporary: false,
    funding_intent_created: false,
    automatic_credit_enabled: false,
    minimum_amount_minor: 100,
    maximum_amount_minor: 5_000_000,
    daily_limit_minor: 10_000_000,
};

const fundingQrMerchantProfile = {
    name: 'Treasury Desk',
    city: 'Manila',
    merchant_category_code: '0000',
    merchant_name_template: '{name} - {city}',
    rendered_label: 'Treasury Desk - Manila',
    maximum_label_length: 25,
    uppercase: false,
    application_name: 'X-Change',
    template_options: [
        { value: '{name}', label: 'Name' },
        { value: '{name} - {city}', label: 'Name + City' },
        { value: '{app_name} - {name}', label: 'x-change + Name' },
    ],
    category_options: [],
    presentation_only: false as const,
    controls_routing: false as const,
    controls_settlement: true as const,
};

const fundingRealtime = {
    enabled: true,
    channel: 'x-change.funding.opaque-owner-token',
    event: '.FundingProjectionChanged' as const,
    workflow_event: '.FundingRequestChanged' as const,
};

const payCodeFundingPreview = {
    eligible: true,
    status: 'eligible',
    message: 'This Pay Code can be added to Client Funds.',
    code_hint: '••••F9K2',
    amount: '₱20,000.00',
    currency: 'PHP',
    expires_at: '2026-08-01T08:00:00+08:00',
    provider_calls: false as const,
    inspection_token:
        'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ012345678901',
};

const fundingRequestReadModel = {
    schema: 'x-change.cockpit.account-funding-requests.v1',
    requests: [
        {
            reference: '01J-REQUEST-1',
            type: 'bank_transfer',
            type_label: 'Bank transfer',
            requested_value: '₱20,000.00',
            recognized_value: '₱20,000.00',
            currency: 'PHP',
            status: 'pay_code_issued',
            receipt_status: 'funding',
            receipt_status_label: 'Adding funds',
            description: 'Matched corporate bank transfer.',
            transfer: {
                provider: 'netbank',
                target_label: 'NetBank ••••0019',
                reference_hint: '••••1236',
                window: 'recent' as const,
                window_label: 'Last 10 minutes',
                requested_amount: '₱20,000.00',
                matching_adjustment: '₱5.37',
                expected_amount: '₱20,005.37',
                instruction_status: 'reserved',
                instruction_expires_at: '2026-07-25T08:10:00+08:00',
                full_expected_amount_is_credited: true,
                verification_status: 'ready_to_check',
                last_checked_at: null,
                can_check: true,
                provider_authority_required: true as const,
            },
            submitted_at: '2026-07-25T08:00:00+08:00',
            completed_at: null,
            evidence: {
                attachment_count: 1,
                pending_count: 0,
                accepted_count: 1,
                envelope_status: 'locked',
                documents: [
                    {
                        id: 81,
                        type: 'BANK_TRANSFER_PROOF',
                        filename: 'bank-transfer-proof.pdf',
                        mime_type: 'application/pdf',
                        size: 24000,
                        review_status: 'accepted',
                        url: '/x/cockpit/funding/requests/01J-REQUEST-1/evidence/81',
                    },
                ],
            },
            pay_code: {
                request_reference: '01J-REQUEST-1',
                code: 'FUNDF9K2',
                display_code: 'FUNDF9K2',
                last_four: 'F9K2',
                status: 'awaiting_system_treasury',
                amount: '₱20,000.00',
                voucher_type: 'payable',
                collection_mode: 'system_treasury',
                can_claim: false,
                can_copy: true,
                expires_at: '2026-08-01T08:00:00+08:00',
            },
        },
    ],
    notices: [],
    review_queue: [],
    bank_transfer: {
        enabled: true,
        provider: 'netbank',
        institution: 'NetBank',
        account_name: 'X-Change Sandbox',
        account_number: '113-001-00001-9',
        currency: 'PHP',
        minimum_requested_amount_minor: 10_000,
        minimum_requested_amount: '₱100.00',
        reserved_exact_amounts_enabled: true,
        minimum_adjustment: '₱3.17',
        maximum_adjustment: '₱5.37',
        instruction_valid_for_minutes: 10,
        full_expected_amount_is_credited: true as const,
        automatic_credit_window_minutes: 10,
        windows: [
            {
                value: 'recent' as const,
                label: 'Last 10 minutes',
                automatic: true,
            },
            {
                value: 'last_hour' as const,
                label: 'Last hour',
                automatic: false,
            },
            {
                value: 'today' as const,
                label: 'Today',
                automatic: false,
            },
        ],
        sender_reference_authority: false as const,
    },
    controls: {
        attachments_enabled: true,
        evidence_authorizes_credit: false,
        maker_checker_required: true,
        reviewer: false,
        provider_payout_enabled: false,
    },
    redactions: {},
};

const fundingActivityReadModel = {
    schema: 'x-change.cockpit.funding-activity.v1',
    items: [
        {
            key: 'request:01J-REQUEST-1',
            source: 'funding_request',
            reference: '01J-REQUEST-1',
            display_reference: 'FUNDF9K2',
            method: 'bank_transfer',
            method_label: 'Bank Transfer',
            amount: '₱20,005.37',
            status: 'processing',
            status_label: 'Processing',
            updated_at: '2026-07-25T08:00:00+08:00',
            timestamps: {
                requested_at: '2026-07-25T08:00:00+08:00',
                observed_at: null,
                recognized_at: null,
            },
            summary: 'NetBank ••••0019 · ₱20,000.00 + ₱5.37 match',
            action_keys: ['view_instructions', 'check_provider'],
            request_reference: '01J-REQUEST-1',
            pay_code: fundingRequestReadModel.requests[0].pay_code,
            transfer: fundingRequestReadModel.requests[0].transfer,
        },
    ],
    filters: [
        { key: 'all', label: 'All' },
        { key: 'qr_ph', label: 'QR Ph' },
        { key: 'bank_transfer', label: 'Bank Transfer' },
        { key: 'pay_code', label: 'Pay Code' },
        { key: 'reviewed_value', label: 'Reviewed Value' },
    ],
    redactions: {
        payer_identity_exposed: false,
        provider_transaction_id_exposed: false,
        raw_evidence_exposed: false,
    },
};

function qrFundingActivity(
    reference: string,
    amount: string,
    status: 'under_review' | 'recognized',
    statusLabel: string,
    options: {
        approvalReference?: string | null;
        provisional?: boolean;
    } = {},
) {
    return {
        ...fundingActivityReadModel,
        items: [
            {
                key: `standing_receipt:${reference}`,
                source: 'standing_funding_receipt',
                reference,
                display_reference: reference,
                method: 'qr_ph',
                method_label: 'QR Ph',
                amount,
                status,
                status_label: statusLabel,
                updated_at: '2026-07-25T08:55:00+00:00',
                timestamps: {
                    requested_at: null,
                    observed_at: '2026-07-25T08:54:00+00:00',
                    recognized_at:
                        status === 'recognized'
                            ? '2026-07-25T08:55:00+00:00'
                            : null,
                },
                summary: options.provisional
                    ? 'NetBank pending · provisional'
                    : 'NetBank settled',
                action_keys: options.approvalReference
                    ? ['approve_receipt']
                    : [],
                approval_reference: options.approvalReference ?? null,
                provisional: options.provisional ?? false,
            },
        ],
    };
}

describe('Cockpit Funding foundation', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        routerPostMock.mockClear();
        routerReloadMock.mockClear();
        usePollMock.mockClear();
        vi.mocked(useEcho).mockClear();
        echoCallback.current = null;
        workflowEchoCallback.current = null;
    });

    it('renders provider-verified funding posture and opens the reusable QR only on request', async () => {
        const fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({
                schema: 'x-change.cockpit.standing-funding-address.v1',
                address: standingFundingAddress,
            }),
        });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                selected_account_funds: { mode: 'dedicated', amount_minor: 0 },
                cockpit_header_read_model: cockpitHeaderReadModel,
                funding_read_model: fundingReadModel,
                standing_funding_address: standingFundingAvailability,
                funding_qr_merchant_profile: fundingQrMerchantProfile,
                funding_realtime: fundingRealtime,
            },
        });
        await flushPromises();

        expect(fetch).not.toHaveBeenCalled();
        expect(wrapper.get('[data-testid="funding-selected-account"]').text()).toContain('Platform shared NetBank account');
        expect(wrapper.get('[data-testid="funding-selected-account"] a').attributes('href')).toBe('/x/cockpit/accounts');
        expect(
            wrapper
                .get('[data-testid="open-standing-funding-address"]')
                .text(),
        ).toContain('Show QR Ph');

        expect(
            wrapper.get('[data-testid="cockpit-funding-page"]').text(),
        ).toContain('Account Funding');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-activity-loading"]')
                .attributes('aria-label'),
        ).toBe('Loading funding activity');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').classes(),
        ).toContain('py-3');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').classes(),
        ).not.toContain('bg-slate-950');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-orientation"]')
                .classes(),
        ).toEqual(expect.arrayContaining(['hidden', 'md:block']));
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-summary-strip"]')
                .findAll('article'),
        ).toHaveLength(6);
        const summaryCards = wrapper
            .get('[data-testid="cockpit-funding-summary-strip"]')
            .findAll('article');
        expect(summaryCards[0].text()).toContain('The top bar shows all accounts combined.');
        expect(summaryCards.map((card) => card.text())).toEqual([
            expect.stringContaining('This bank account₱0.00'),
            expect.stringContaining('Outstanding Pay Codes₱4,950.00'),
            expect.stringContaining('Awaiting Funds1'),
            expect.stringContaining('Settled Funding₱24,950.00'),
            expect.stringContaining('Open Suspense1'),
            expect.stringContaining('Recovery₱200.00'),
        ]);
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-summary-strip"]')
                .classes(),
        ).toEqual(
            expect.arrayContaining([
                'overflow-x-auto',
                'snap-x',
                'snap-mandatory',
                'lg:grid-cols-6',
                'lg:overflow-visible',
            ]),
        );
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-summary-client-funds"]')
                .classes(),
        ).toEqual(
            expect.arrayContaining([
                'min-w-[9.5rem]',
                'snap-start',
                'snap-always',
                'lg:min-w-0',
            ]),
        );
        expect(
            wrapper
                .get('[data-testid="funding-mode-self_top_up"]')
                .attributes('aria-selected'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-mode-switcher"]')
                .get('[role="tablist"]')
                .classes(),
        ).toContain('grid-cols-3');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-header"]')
                .find('[data-testid="cockpit-funding-summary-strip"]')
                .exists(),
        ).toBe(true);
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-header"]')
                .find('[data-testid="cockpit-funding-mode-switcher"]')
                .exists(),
        ).toBe(true);
        const methodPanelHeaders = wrapper.findAll(
            '[data-testid="funding-method-panel-header"]',
        );
        const methodPanelActions = wrapper.findAll(
            '[data-testid="funding-method-panel-action"]',
        );
        expect(methodPanelHeaders).toHaveLength(3);
        expect(methodPanelActions).toHaveLength(3);
        for (const methodPanelTestId of [
            'funding-method-panel-qr-ph',
            'funding-method-panel-bank-transfer',
            'pay-code-funding-primary',
        ]) {
            const methodPanel = wrapper.get(
                `[data-testid="${methodPanelTestId}"]`,
            );

            expect(methodPanel.classes()).not.toContain('min-h-[18.5rem]');
            expect(methodPanel.classes()).not.toContain('sm:min-h-[21.5rem]');
        }
        expect(methodPanelHeaders[0].classes()).toEqual(
            expect.arrayContaining(['min-h-28', 'sm:min-h-24']),
        );
        expect(methodPanelHeaders[1].classes()).toEqual(
            methodPanelHeaders[0].classes(),
        );
        expect(methodPanelHeaders[2].classes()).toEqual(
            methodPanelHeaders[0].classes(),
        );
        expect(methodPanelHeaders.map((header) => header.text())).toEqual([
            expect.stringContaining(
                'Scan your reusable QR Ph code, then check NetBank for confirmed funds.',
            ),
            expect.stringContaining('We’ll reserve a unique transfer amount.'),
            expect.stringContaining(
                'Add funds with a one-time Pay Code without a provider payout.',
            ),
        ]);
        expect(
            wrapper
                .get('[data-testid="funding-mode-pay_code"]')
                .attributes('aria-selected'),
        ).toBe('false');
        for (const fundingMode of [
            'self_top_up',
            'bank_transfer',
            'pay_code',
        ]) {
            expect(
                wrapper
                    .get(`[data-testid="funding-mode-icon-${fundingMode}"]`)
                .attributes('aria-hidden'),
            ).toBe('true');
        }

        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper
                .get('[data-testid="check-standing-funding-history-icon"]')
                .attributes('aria-hidden'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="funding-qr-update-icon"]')
                .attributes('aria-hidden'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="reserve-bank-transfer-amount-icon"]')
                .attributes('aria-hidden'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="inspect-pay-code-funding-icon"]')
                .attributes('aria-hidden'),
        ).toBe('true');
        expect(
            wrapper.html().indexOf('cockpit-funding-summary-strip'),
        ).toBeLessThan(
            wrapper.html().indexOf('cockpit-standing-funding-address'),
        );
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).toContain('Bank verified');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).toContain('Add funds using QR Ph, bank transfer, or Pay Code.');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).toContain(
            'Funds appear in your Account only after confirmation from the bank or payment provider.',
        );
        expect(
            wrapper.findAll('[data-testid="funding-confirmation-notice"]'),
        ).toHaveLength(1);
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).not.toContain('Funding workspace');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).not.toContain('Manual load');
        expect(wrapper.text()).toContain('NetBank');
        expect(wrapper.text()).toContain('Shared · Platform-managed');
        expect(wrapper.text()).toContain('Paynamics');
        expect(wrapper.text()).toContain('₱24,950.00');
        expect(wrapper.text()).toContain('Amount Mismatch');
        expect(wrapper.text()).toContain('Request exact evidence match');
        expect(wrapper.text()).toContain('Reconciliation approval queue');
        expect(wrapper.text()).toContain('Approve and execute');
        expect(wrapper.text()).toContain(
            'amount and evidence inputs are disabled',
        );
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('Liquidity & reconciliation');
        expect(
            wrapper
                .get('[data-testid="funding-treasury-portfolio"]')
                .attributes('open'),
        ).toBeUndefined();
        expect(
            wrapper
                .get('[data-testid="funding-treasury-oversight-summary"]')
                .text(),
        ).toContain('Treasury oversight');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('NetBank liquidity fresh');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('Provider Inventory');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('Position control');
        expect(
            wrapper.get('[data-testid="funding-settlement-safeguards"]').text(),
        ).toContain('Settlement safeguards');
        expect(
            wrapper.get('[data-testid="funding-settlement-safeguards"]').text(),
        ).toContain('Manual credit');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('₱24,950.00');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('Internal positions reconciled');
        expect(
            wrapper.get('[data-testid="funding-liquidity-control"]').text(),
        ).not.toContain('₱30,000.00');
        expect(
            wrapper
                .get('[data-testid="funding-treasury-provider-breakdown"]')
                .attributes('open'),
        ).toBeUndefined();
        expect(
            wrapper
                .get('[data-testid="funding-treasury-provider-breakdown"]')
                .text(),
        ).toContain('Provider Liquidity');
        expect(
            wrapper
                .get('[data-testid="funding-treasury-provider-breakdown"]')
                .text(),
        ).toContain('deferred Accounting Wave');
        expect(
            wrapper
                .get('[data-testid="funding-treasury-provider-breakdown"]')
                .text(),
        ).toContain('Internal positions reconciled');
        expect(
            wrapper
                .get('[data-testid="funding-provider-controls"]')
                .attributes('open'),
        ).toBeUndefined();
        expect(
            wrapper.get('[data-testid="funding-provider-controls"]').text(),
        ).toContain('Treasury controls');
        expect(
            wrapper.get('[data-testid="funding-provider-controls"]').text(),
        ).toContain('Provider diagnostics');
        expect(
            wrapper.get('[data-testid="funding-provider-controls"]').text(),
        ).not.toContain('Secondary controls');
        expect(
            wrapper
                .get('[data-testid="funding-exception-controls"]')
                .attributes('open'),
        ).toBeUndefined();
        expect(
            wrapper.get('[data-testid="cockpit-funding-activity"]').text(),
        ).toContain('One-time Funding Intent History');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-activity"]')
                .element.closest('[data-testid="funding-provider-controls"]'),
        ).not.toBeNull();
        expect(
            wrapper
                .get('[data-testid="standing-funding-address-qr"]')
                .attributes('src'),
        ).toBe('data:image/png;base64,REUSABLE');
        expect(wrapper.text()).toContain('Check NetBank');
        expect(wrapper.text()).toContain('QR Ph');
        expect(
            wrapper
                .get('[data-testid="cockpit-standing-funding-address"]')
                .text(),
        ).not.toContain('915001234567890123456');
        expect(
            wrapper
                .get('[data-testid="cockpit-standing-funding-address"]')
                .text(),
        ).not.toContain('production rejects this scheme');
        expect(
            wrapper.get('[data-testid="funding-provider-controls"]').text(),
        ).toContain('production rejects this scheme');
        expect(wrapper.text()).not.toContain('Purpose bound');
        expect(wrapper.text()).not.toContain('Reusable address');
        expect(wrapper.text()).not.toContain('Stable NetBank QR Ph address');
        expect(wrapper.text()).not.toContain('Payer enters amount');
        expect(wrapper.text()).not.toContain('Per-transfer range');
        expect(wrapper.text()).not.toContain(
            'Scanning the QR does not itself change the Account',
        );
        expect(
            wrapper.get('[data-testid="funding-qr-merchant-profile"]').text(),
        ).toContain('Update QR');
        expect(
            wrapper.get('[data-testid="funding-qr-merchant-profile"]').text(),
        ).toContain('Merchant label');
        expect(
            wrapper.get('[data-testid="funding-qr-merchant-profile"]').text(),
        ).not.toContain('QR presentation');
        expect(
            wrapper
                .get('[data-testid="funding-qr-merchant-profile"]')
                .findAll('input[type="text"]')
                .map((input) => (input.element as HTMLInputElement).value),
        ).toEqual(['Treasury Desk', 'Manila']);
        expect(wrapper.text()).not.toContain('Reveal Account Funding QR');
        expect(wrapper.text()).not.toContain(
            'Reveal your reusable QR Ph address',
        );
        expect(wrapper.text()).not.toContain('Hide sensitive QR');
        expect(wrapper.text()).not.toContain('Top up an exact amount');
        expect(wrapper.text()).not.toContain('Create one-time instructions');
        expect(wrapper.text()).not.toContain('provider transaction');
        expect(wrapper.findAll('table tbody tr')).toHaveLength(1);
        expect(wrapper.get('table').classes()).toContain('min-w-[56rem]');
        expect(usePollMock).toHaveBeenCalledWith(
            5000,
            expect.objectContaining({
                only: [
                    'cockpit_header_read_model',
                    'selected_account_funds',
                    'funding_read_model',
                    'funding_requests',
                    'funding_activity',
                    'funding_notice',
                ],
            }),
            {
                autoStart: true,
                mode: 'rest',
            },
        );
    });

    it('omits Treasury oversight for an ordinary Account holder', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    suspense_cases: fundingReadModel.suspense_cases.map(
                        (fundingCase) => ({
                            ...fundingCase,
                            allowed_actions: [],
                        }),
                    ),
                    approval_queue: [],
                    treasury_positions: [],
                    treasury_portfolio: undefined,
                    controls: {
                        ...fundingReadModel.controls,
                        can_view_treasury_controls: false,
                        can_refresh_provider_liquidity: false,
                        can_manage_treasury_reconciliation: false,
                    },
                },
            },
        });

        expect(
            wrapper.find('[data-testid="funding-treasury-portfolio"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="funding-liquidity-refresh"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('Provider Inventory');
        expect(wrapper.text()).not.toContain('Reconciliation approval queue');
        expect(
            wrapper
                .find('[data-testid="funding-settlement-safeguards"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="funding-provider-controls"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('Treasury controls');
        expect(wrapper.text()).not.toContain('Provider diagnostics');
        expect(wrapper.text()).not.toContain('One-time Funding Intent History');
        expect(wrapper.text()).not.toContain('Available providers');
        expect(wrapper.text()).toContain('Operating as: Account holder');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).toContain('Bank verified');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).not.toContain('Authority');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).not.toContain('Posting');
        expect(
            wrapper.get('[data-testid="cockpit-funding-header"]').text(),
        ).not.toContain('Manual load');
        expect(wrapper.text()).toContain('QR Ph');
        expect(wrapper.text()).toContain('Funding Activity');
    });

    it('offers paid order recovery without exposing Treasury approval to the Account holder', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    suspense_cases: [{
                        ...fundingReadModel.suspense_cases[0],
                        reason: 'on_demand_issuance_provider_evidence_mismatch',
                        order_reference: '01M4MCB3HVBXP77T3TQMXW8PJF',
                        payment_minor: 52_100,
                        currency: 'PHP',
                        allowed_actions: ['recover_paid_on_demand_issuance'],
                    }],
                    approval_queue: [],
                    controls: {
                        ...fundingReadModel.controls,
                        can_manage_treasury_reconciliation: false,
                    },
                },
            },
        });

        expect(wrapper.text()).toContain('Recover paid Pay Code');
        expect(wrapper.text()).toContain('01M4MCB3HVBXP77T3TQMXW8PJF');
        expect(wrapper.text()).toContain('₱521.00');
        expect(wrapper.text()).toContain('Do not pay again.');
        expect(wrapper.text()).not.toContain('Approve and execute');
    });

    it('offers the issuer a way to finish a recovery request already awaiting approval', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    suspense_cases: [{
                        ...fundingReadModel.suspense_cases[0],
                        reason: 'on_demand_issuance_provider_evidence_mismatch',
                        order_reference: '01M4MCB3HVBXP77T3TQMXW8PJF',
                        payment_minor: 52_100,
                        currency: 'PHP',
                        pending_approval: true,
                        pending_action: 'recover_paid_on_demand_issuance',
                        pending_request_reference: '01M4MMY4TEBG5JV8PGSNXVC8ET',
                        allowed_actions: [],
                    }],
                    approval_queue: [],
                    controls: {
                        ...fundingReadModel.controls,
                        can_manage_treasury_reconciliation: false,
                    },
                },
            },
        });

        expect(wrapper.text()).toContain('Complete Pay Code recovery');
        expect(wrapper.text()).not.toContain('independent approval');
        const completeRecovery = wrapper.findAll('button')
            .find((button) => button.text().includes('Complete Pay Code recovery'));
        expect(completeRecovery).toBeDefined();
    });

    it('explains when stale provider liquidity pauses issuance capacity', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    treasury_portfolio: {
                        ...fundingReadModel.treasury_portfolio,
                        connections:
                            fundingReadModel.treasury_portfolio.connections.map(
                                (connection) =>
                                    connection.provider === 'netbank'
                                        ? {
                                              ...connection,
                                              provider_liquidity_is_stale: true,
                                              provider_liquidity_status:
                                                  'stale',
                                              provider_liquidity_checked_at:
                                                  '2026-07-23T18:12:00+08:00',
                                              issuance_capacity: null,
                                              issuance_capacity_minor: null,
                                          }
                                        : connection,
                            ),
                    },
                },
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        expect(
            wrapper.get('[data-testid="funding-liquidity-freshness"]').text(),
        ).toContain('NetBank liquidity stale');
        expect(
            wrapper.get('[data-testid="funding-liquidity-freshness"]').text(),
        ).toContain('Jul 23, 2026');
        expect(
            wrapper.get('[data-testid="funding-liquidity-refresh"]').text(),
        ).toBe('Refresh liquidity');
    });

    it('requests a server-resolved liquidity refresh without financial input', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        expect(
            wrapper.get('[data-testid="funding-liquidity-freshness"]').text(),
        ).toContain('NetBank liquidity fresh');

        await wrapper
            .get('[data-testid="funding-liquidity-refresh"]')
            .trigger('click');

        expect(routerPostMock).toHaveBeenCalledOnce();
        expect(routerPostMock.mock.calls[0]?.[0]).toMatchObject({
            url: '/x/cockpit/funding/liquidity-refreshes',
            method: 'post',
        });
        expect(routerPostMock.mock.calls[0]?.[1]).toEqual({});
    });

    it('keeps three funding paths primary and removes exceptional path navigation', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                    status: 'not_configured',
                },
                funding_simulation: fundingSimulation,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        expect(
            wrapper
                .get('[data-testid="funding-mode-self_top_up"]')
                .attributes('aria-selected'),
        ).toBe('true');
        expect(
            wrapper.find('[data-testid="exact-amount-self-top-up"]').exists(),
        ).toBe(false);
        expect(
            wrapper
                .find('[data-testid="funding-mode-funding_intent"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="funding-advanced-paths"]').exists(),
        ).toBe(false);
        expect(
            wrapper
                .find('[data-testid="funding-mode-reviewed_value"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="funding-mode-simulation"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('Other funding options');

        await wrapper
            .get('[data-testid="funding-mode-pay_code"]')
            .trigger('click');
        await nextTick();

        expect(fetch).not.toHaveBeenCalled();
        expect(
            wrapper
                .get('[data-testid="funding-mode-pay_code"]')
                .attributes('aria-selected'),
        ).toBe('true');
        expect(
            wrapper.get('#funding-panel-pay_code').attributes('style'),
        ).not.toContain('display: none');
        expect(
            wrapper.find('[data-testid="funding-mode-description"]').exists(),
        ).toBe(false);

        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps Pay Code and Reviewed Value as distinct funding methods', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                pay_code_funding_preview: payCodeFundingPreview,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        await wrapper
            .get('[data-testid="funding-mode-pay_code"]')
            .trigger('click');
        await nextTick();

        const panel = wrapper.get('[data-testid="cockpit-pay-code-funding"]');

        expect(panel.text()).toContain('Pay Code');
        expect(panel.text()).toContain(
            'Add funds with a one-time Pay Code without a provider payout.',
        );
        expect(
            panel
                .get('[data-testid="pay-code-funding-inspection-form"] input')
                .attributes('placeholder'),
        ).toBe('Enter Pay Code');
        expect(panel.text()).toContain('Check the code');
        expect(panel.text().match(/Check the code/g)).toHaveLength(1);
        expect(panel.text()).toContain('Check Code');
        expect(panel.text()).toContain('••••F9K2');
        expect(panel.text()).toContain('₱20,000.00');
        expect(panel.text()).toContain('Confirm Account funding');
        expect(panel.text()).toContain('Ready to add');
        expect(panel.text()).toContain(
            'Code checked. No funds have moved yet.',
        );
        expect(panel.text()).toContain('Add ₱20,000.00 to my Account');
        expect(panel.text()).toContain('no provider payout');
        expect(
            panel.find('[data-testid="funding-request-form"]').exists(),
        ).toBe(false);

        const reviewedWrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                pay_code_funding_preview: payCodeFundingPreview,
                funding_workspace_mode: 'reviewed_value',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        const reviewedValuePanel = reviewedWrapper.get(
            '[data-testid="cockpit-reviewed-value-funding"]',
        );

        expect(reviewedValuePanel.text()).toContain('Request a value review');
        expect(reviewedValuePanel.text()).toContain('Message');
        expect(reviewedValuePanel.text()).toContain('(optional)');
        expect(reviewedValuePanel.text()).toContain(
            'Add proof or transfer details',
        );
        expect(reviewedValuePanel.text()).toContain('Evidence document');
        expect(
            reviewedValuePanel
                .get('[data-testid="funding-request-evidence"]')
                .attributes('accept'),
        ).toContain('application/pdf');
        expect(reviewedValuePanel.text()).not.toContain('Verification details');
        expect(reviewedValuePanel.text()).not.toContain('Submit for Review');
        expect(
            reviewedWrapper.get('[data-testid="funding-activity"]').text(),
        ).toContain('Funding Activity');
        expect(
            panel
                .find('[data-testid="claim-reviewed-funding-pay-code"]')
                .exists(),
        ).toBe(false);
        expect(reviewedValuePanel.text()).not.toContain('wallet');
        expect(reviewedValuePanel.text()).not.toContain(
            'Two different operators',
        );
        expect(reviewedValuePanel.text()).not.toContain('1 · Request');
        expect(reviewedValuePanel.text()).not.toContain(
            '2 · Verify and reserve',
        );
        expect(reviewedValuePanel.text()).not.toContain('3 · Claim once');
        expect(
            reviewedWrapper
                .find('[data-testid="open-funding-request-modal"]')
                .exists(),
        ).toBe(false);
        expect(
            reviewedWrapper
                .find('[data-testid="funding-request-modal"]')
                .exists(),
        ).toBe(false);
    });

    it('keeps privileged maker-checker controls out of the requester workspace', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: {
                    ...fundingRequestReadModel,
                    review_queue: [
                        {
                            reference: '01J-REQUEST-1',
                            type: 'bank_transfer',
                            type_label: 'Bank transfer',
                            requested_value: '₱20,000.00',
                            recognized_value: '₱20,000.00',
                            requested_value_minor: 2_000_000,
                            currency: 'PHP',
                            status: 'awaiting_approval',
                            description: 'Matched corporate bank transfer.',
                            evidence_reference: 'bank-match:1001',
                            connection_reference: 'netbank-primary',
                            maker_id: '41',
                            can_prepare: false,
                            can_approve: true,
                        },
                    ],
                    controls: {
                        ...fundingRequestReadModel.controls,
                        reviewer: true,
                    },
                },
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        await wrapper
            .get('[data-testid="funding-mode-pay_code"]')
            .trigger('click');

        expect(
            wrapper
                .find('[data-testid="funding-request-review-queue"]')
                .exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('Approve and fund Account');
        expect(wrapper.text()).not.toContain(
            'Record backing and request approval',
        );
    });

    it('shows and copies the newly requested Pay Code and follow-up message', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', {
            clipboard: { writeText },
        });
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: {
                    ...fundingRequestReadModel,
                    requests: [
                        {
                            ...fundingRequestReadModel.requests[0],
                            type: 'unspecified',
                            transfer: null,
                            status: 'submitted',
                            receipt_status: 'pending',
                            receipt_status_label: 'Pending',
                            pay_code: {
                                ...fundingRequestReadModel.requests[0].pay_code,
                                code: 'FUNDABCD',
                                display_code: 'FUNDABCD',
                                status: 'locked_pending_review',
                            },
                        },
                    ],
                },
                funding_request_submitted_reference: '01J-REQUEST-1',
                funding_workspace_mode: 'reviewed_value',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        const result = wrapper.get('[data-testid="funding-request-result"]');
        const buttons = result.findAll('button');

        expect(result.text()).toContain('Review requested');
        expect(result.text()).toContain('₱20,000.00');
        expect(result.text()).toContain('FUNDABCD');
        expect(result.text()).toContain('Pending');

        await buttons[0].trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenCalledWith('FUNDABCD');

        await buttons[1].trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenCalledWith(
            'Please process my ₱20,000.00 Account Funding request. Pay Code: FUNDABCD.',
        );
    });

    it('checks a bank transfer through the owner-scoped Wayfinder route', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                funding_activity: fundingActivityReadModel,
                funding_workspace_mode: 'bank_transfer',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        const activity = wrapper.get('[data-testid="funding-activity"]');

        expect(
            wrapper.get('[data-testid="bank-transfer-funding-form"]').text(),
        ).toContain('Get bank transfer instructions');
        expect(
            wrapper.get('[data-testid="bank-transfer-funding-form"]').text(),
        ).toContain('Amount to add');
        expect(activity.text()).toContain('₱20,005.37');
        expect(activity.text()).toContain('₱20,000.00 + ₱5.37 match');
        expect(activity.text()).toContain('NetBank ••••0019');

        await activity
            .get(
                '[data-testid="funding-activity-action-check_provider-request:01J-REQUEST-1"]',
            )
            .trigger('click');

        expect(routerPostMock).toHaveBeenCalledWith(
            '/x/cockpit/funding/requests/01J-REQUEST-1/transfer-checks',
            {},
            expect.objectContaining({
                preserveScroll: true,
            }),
        );
    });

    it('keeps issued instructions on their saved account when the default changes', async () => {
        const request = fundingRequestReadModel.requests[0];
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: {
                    ...fundingRequestReadModel,
                    bank_transfer: {
                        ...fundingRequestReadModel.bank_transfer,
                        default_account: 'shared',
                        account_options: [
                            { value: 'shared', label: 'Shared account ••••0019' },
                            { value: '68', label: 'Your account ••••0068' },
                        ],
                    },
                    requests: [{
                        ...request,
                        transfer: {
                            ...request.transfer!,
                            account_number: '113-001-00006-8',
                        },
                    }],
                },
                funding_request_submitted_reference: request.reference,
                funding_workspace_mode: 'bank_transfer',
            },
            attachTo: document.body,
        });
        await nextTick();

        expect((wrapper.get('[data-testid="bank-transfer-account"]').element as HTMLSelectElement).value).toBe('shared');
        const instructions = document.querySelector('[data-testid="bank-transfer-instructions"]');
        expect(instructions?.textContent).toContain('113-001-00006-8');
        wrapper.unmount();
    });

    it('opens persistent bank transfer instructions in a closable dialog', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                funding_activity: fundingActivityReadModel,
                funding_request_submitted_reference: '01J-REQUEST-1',
                funding_workspace_mode: 'bank_transfer',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
            attachTo: document.body,
        });

        await nextTick();

        const dialog = document.querySelector<HTMLElement>(
            '[data-testid="bank-transfer-instruction-dialog"]',
        );

        expect(dialog?.textContent).toContain('Bank transfer instructions');
        expect(dialog?.textContent).toContain('₱20,005.37');
        expect(dialog?.textContent).toContain('113-001-00001-9');
        expect(dialog?.textContent).toContain('InstaPay');
        expect(dialog?.textContent).toContain('PESONet');
        expect(dialog?.textContent).toContain('Check NetBank');

        const closeButton = dialog?.querySelector<HTMLButtonElement>(
            '[data-testid="close-bank-transfer-instructions"]',
        );

        expect(closeButton).toBeDefined();
        await new DOMWrapper(closeButton as HTMLButtonElement).trigger('click');
        await flushPromises();
        expect(
            (
                wrapper.vm as unknown as {
                    bankTransferInstructionsOpen: boolean;
                }
            ).bankTransferInstructionsOpen,
        ).toBe(false);

        expect(
            document.querySelector(
                '[data-testid="bank-transfer-instruction-dialog"]',
            ),
        ).toBeNull();
        await wrapper
            .get(
                '[data-testid="funding-activity-action-view_instructions-request:01J-REQUEST-1"]',
            )
            .trigger('click');
        await nextTick();

        expect(
            document.querySelector(
                '[data-testid="bank-transfer-instruction-dialog"]',
            ),
        ).not.toBeNull();

        wrapper.unmount();
    });

    it('selects a bank transfer amount below the configured minimum', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                funding_workspace_mode: 'bank_transfer',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
            attachTo: document.body,
        });
        const amount = wrapper.get<HTMLInputElement>(
            '[data-testid="bank-transfer-amount"]',
        );
        const select = vi.spyOn(amount.element, 'select');

        await amount.setValue('99.99');
        await wrapper
            .get('[data-testid="bank-transfer-funding-form"]')
            .trigger('submit');

        expect(
            wrapper.get('[data-testid="bank-transfer-funding-form"]').text(),
        ).toContain('Minimum bank transfer amount is ₱100.00.');
        expect(document.activeElement).toBe(amount.element);
        expect(select).toHaveBeenCalledOnce();

        wrapper.unmount();
    });

    it('selects and focuses a common bank transfer amount', async () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_requests: fundingRequestReadModel,
                funding_workspace_mode: 'bank_transfer',
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
            attachTo: document.body,
        });
        const amount = wrapper.get<HTMLInputElement>(
            '[data-testid="bank-transfer-amount"]',
        );
        const select = vi.spyOn(amount.element, 'select');
        const quickAmounts = wrapper.get(
            '[data-testid="bank-transfer-quick-amounts"]',
        );
        const form = wrapper.get('[data-testid="bank-transfer-funding-form"]');
        const submit = wrapper.get(
            '[data-testid="reserve-bank-transfer-amount"]',
        );

        expect(form.classes()).toContain('min-w-0');
        expect(quickAmounts.classes()).toEqual(
            expect.arrayContaining([
                'min-w-0',
                'grid-cols-2',
                'min-[360px]:grid-cols-3',
            ]),
        );
        expect(submit.classes()).toEqual(
            expect.arrayContaining([
                'w-full',
                'min-w-0',
                'max-w-full',
                'whitespace-normal',
                'sm:w-auto',
            ]),
        );

        expect(
            quickAmounts.findAll('button').map((button) => button.text()),
        ).toEqual(['₱100', '₱500', '₱1,000', '₱5,000', '₱10,000']);

        const quickAmount = wrapper.get(
            '[data-testid="bank-transfer-quick-amount-100000"]',
        );
        await quickAmount.trigger('click');
        await nextTick();

        expect(amount.element.value).toBe('1000.00');
        expect(quickAmount.attributes('aria-pressed')).toBe('true');
        expect(document.activeElement).toBe(amount.element);
        expect(select).toHaveBeenCalledOnce();

        wrapper.unmount();
    });

    it('refreshes balance projections once for a valid private funding event', async () => {
        vi.useFakeTimers();
        mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
                funding_realtime: fundingRealtime,
            },
        });

        echoCallback.current?.({
            schema: 'x-change.funding-projection-changed.v1',
            event_id: 'event-1',
            reason: 'account_funding_settled',
            occurred_at: '2026-07-24T09:00:00+08:00',
        });
        echoCallback.current?.({
            schema: 'x-change.funding-projection-changed.v1',
            event_id: 'event-1',
            reason: 'account_funding_settled',
            occurred_at: '2026-07-24T09:00:00+08:00',
        });
        await vi.runAllTimersAsync();

        expect(routerReloadMock).toHaveBeenCalledOnce();
        expect(routerReloadMock).toHaveBeenCalledWith(expect.objectContaining({
            only: [
                'cockpit_header_read_model',
                'selected_account_funds',
                'funding_read_model',
                'funding_requests',
                'funding_activity',
            ],
        }));
        vi.useRealTimers();
    });

    it('does not open a realtime connection unless broadcasting is explicitly enabled', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
                funding_realtime: {
                    ...fundingRealtime,
                    enabled: false,
                },
            },
        });

        expect(useEcho).not.toHaveBeenCalled();
    });

    it('refreshes request history for a valid private workflow event', () => {
        mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
                funding_realtime: fundingRealtime,
            },
        });

        workflowEchoCallback.current?.({
            schema: 'x-change.funding-request-changed.v1',
            event_id: 'request-event-1',
            reason: 'funding_request_changed',
            request_reference: '01J-REQUEST-1',
            status: 'submitted',
            occurred_at: '2026-07-25T08:00:00+08:00',
        });

        expect(routerReloadMock).toHaveBeenCalledOnce();
    });

    it('opens a standing QR, checks sanitized receipts, and approves supervised credit', async () => {
        const fetch = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-address.v1',
                    address: {
                        reference: '01J-STANDING-1',
                        provider: 'netbank',
                        funding_address: '915001234567890123456',
                        masked_funding_address: '•••• 123456',
                        purpose: 'account_funding',
                        recognition_mode: 'supervised',
                        status: 'active',
                        currency: 'PHP',
                        institution: 'NetBank',
                        merchant_name: 'X Change',
                        qr_code: 'data:image/png;base64,REUSABLE',
                        qr_mode: 'static',
                        transaction_type: 'p2m',
                        embedded_amount: false,
                        provider_generated: true,
                        temporary: false,
                        funding_intent_created: false,
                        automatic_credit_enabled: false,
                        minimum_amount_minor: 100,
                        maximum_amount_minor: 5_000_000,
                        daily_limit_minor: 10_000_000,
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-history.v1',
                    observations: [
                        {
                            reference: 'AF-ABC123',
                            gross_amount_minor: 2500,
                            fee_amount_minor: 0,
                            net_amount_minor: 2500,
                            gross_amount: '₱25.00',
                            net_amount: '₱25.00',
                            currency: 'PHP',
                            status: 'awaiting_approval',
                            provider_status: 'settled',
                            applied: false,
                            applied_amount_minor: 0,
                            applied_amount: '₱0.00',
                            applied_at: null,
                            provisional: false,
                            can_approve: true,
                            approval_reference: '01KY8R71ZNS1Y8HTRPQ7QDD41Q',
                            occurred_at: '2026-07-23T01:05:00+00:00',
                            provider_settled_at: '2026-07-23T01:06:00+00:00',
                        },
                    ],
                    checked_at: '2026-07-23T01:07:00+00:00',
                    balance_changed: false,
                    funding_intent_created: false,
                }),
            })
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.account-funding-receipt-approval.v1',
                    receipt: {
                        reference: 'AF-ABC123',
                        status: 'settled',
                        settled_at: '2026-07-23T01:08:00+00:00',
                    },
                    message:
                        'Verified funding was recognized in Treasury Inventory and credited to the Account.',
                }),
            });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_activity: qrFundingActivity(
                    'AF-ABC123',
                    '₱25.00',
                    'under_review',
                    'Under review',
                    {
                        approvalReference: '01KY8R71ZNS1Y8HTRPQ7QDD41Q',
                    },
                ),
                standing_funding_address: standingFundingAvailability,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenNthCalledWith(
            1,
            '/x/cockpit/funding/standing-addresses/netbank',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
                body: JSON.stringify({
                    confirm_account_funding_address: true,
                }),
            }),
        );
        expect(
            wrapper
                .get('[data-testid="standing-funding-address-qr"]')
                .attributes('src'),
        ).toBe('data:image/png;base64,REUSABLE');
        expect(
            wrapper
                .get('[data-testid="cockpit-standing-funding-address"]')
                .text(),
        ).not.toContain('915001234567890123456');
        expect(wrapper.text()).toContain('Merchant label');
        expect(wrapper.text()).toContain('Update QR');

        await wrapper
            .get('[data-testid="check-standing-funding-history"]')
            .trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenNthCalledWith(
            2,
            '/x/cockpit/funding/standing-addresses/netbank/history-checks',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
            }),
        );
        expect(wrapper.text()).toContain('AF-ABC123');
        expect(wrapper.text()).toContain('₱25.00');
        expect(wrapper.text()).toContain('Under review');

        await wrapper
            .get(
                '[data-testid="funding-activity-action-approve_receipt-standing_receipt:AF-ABC123"]',
            )
            .trigger('click');
        await flushPromises();
        await nextTick();

        expect(fetch).toHaveBeenNthCalledWith(
            3,
            '/x/cockpit/funding/standing-addresses/netbank/receipts/01KY8R71ZNS1Y8HTRPQ7QDD41Q/approve',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
            }),
        );
        expect(wrapper.text()).toContain(
            'Verified funding was recognized in Treasury Inventory',
        );
        expect(routerReloadMock).toHaveBeenCalledOnce();
        expect(routerReloadMock).toHaveBeenCalledWith(expect.objectContaining({
            only: [
                'cockpit_header_read_model',
                'selected_account_funds',
                'funding_read_model',
                'funding_requests',
                'funding_activity',
            ],
        }));

        expect(
            wrapper
                .find('[data-testid="hide-standing-funding-address"]')
                .exists(),
        ).toBe(false);
    });

    it('shows a terminal binding-migration state without offering an endless retry', async () => {
        const fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 409,
            json: async () => ({
                schema: 'x-change.cockpit.standing-funding-address-error.v1',
                code: 'standing_funding_address_binding_migration_required',
                message:
                    'This QR Ph funding address requires an approved ledger-binding migration before it can be used again.',
                retryable: false,
                operator_reference: '01J-STANDING-LEGACY',
            }),
        });
        vi.stubGlobal('fetch', fetch);

        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: standingFundingAvailability,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper
                .get(
                    '[data-testid="standing-funding-address-migration-required"]',
                )
                .text(),
        ).toContain('Binding migration required');
        expect(wrapper.text()).toContain('01J-STANDING-LEGACY');
        expect(wrapper.text()).not.toContain('Try again');
        expect(fetch).toHaveBeenCalledOnce();
    });

    it('restores persisted Account Funding Receipts without checking NetBank again', async () => {
        const fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({
                schema: 'x-change.cockpit.standing-funding-address.v1',
                address: standingFundingAddress,
                persisted_history: {
                    observations: [
                        {
                            reference: 'AF-PERSISTED123',
                            gross_amount_minor: 5000,
                            fee_amount_minor: 0,
                            net_amount_minor: 5000,
                            gross_amount: '₱50.00',
                            net_amount: '₱50.00',
                            currency: 'PHP',
                            status: 'settled',
                            provider_status: 'settled',
                            applied: true,
                            applied_amount_minor: 5000,
                            applied_amount: '₱50.00',
                            applied_at: '2026-07-25T08:55:00+00:00',
                            provisional: false,
                            can_approve: false,
                            approval_reference: null,
                            occurred_at: '2026-07-25T08:54:00+00:00',
                            provider_settled_at: '2026-07-25T08:55:00+00:00',
                        },
                    ],
                    last_checked_at: '2026-07-25T08:56:00+00:00',
                    provider_calls: false,
                },
            }),
        });
        vi.stubGlobal('fetch', fetch);

        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_activity: qrFundingActivity(
                    'AF-PERSISTED123',
                    '₱50.00',
                    'recognized',
                    'Recognized',
                ),
                standing_funding_address: standingFundingAvailability,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('AF-PERSISTED123');
        expect(wrapper.text()).toContain('₱50.00');
        expect(wrapper.text()).toContain('Recognized');
        expect(fetch).toHaveBeenCalledOnce();
        expect(fetch).toHaveBeenCalledWith(
            '/x/cockpit/funding/standing-addresses/netbank',
            expect.objectContaining({
                method: 'POST',
            }),
        );
    });

    it('does not fabricate canonical balances when header facts are unavailable', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: {
                    ...standingFundingAvailability,
                    available: false,
                },
            },
        });

        expect(
            wrapper
                .get('[data-testid="cockpit-funding-summary-client-funds"]')
                .text(),
        ).toContain('Not available');
        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-funding-summary-outstanding-pay-codes"]',
                )
                .text(),
        ).toContain('—');
    });

    it('shows a pending NetBank receipt as applied once without confusing it with final settlement', async () => {
        const automaticAddress = {
            ...standingFundingAvailability,
            exists: true,
            recognition_mode: 'automatic' as const,
            automatic_credit_enabled: true as const,
        };
        const appliedReceipt = {
            reference: 'AF-PENDING123',
            gross_amount_minor: 3000,
            fee_amount_minor: 0,
            net_amount_minor: 3000,
            gross_amount: '₱30.00',
            net_amount: '₱30.00',
            currency: 'PHP',
            status: 'settled',
            provider_status: 'pending',
            applied: true,
            applied_amount_minor: 3000,
            applied_amount: '₱30.00',
            applied_at: '2026-07-24T01:05:00+00:00',
            provisional: true,
            can_approve: false,
            approval_reference: null,
            occurred_at: '2026-07-24T01:02:00+00:00',
            provider_settled_at: null,
        };
        const fetch = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-address.v1',
                    address: {
                        reference: '01J-STANDING-AUTO',
                        provider: 'netbank',
                        funding_address: '9150012345678901',
                        masked_funding_address: '•••• 678901',
                        purpose: 'account_funding',
                        recognition_mode: 'automatic',
                        status: 'active',
                        currency: 'PHP',
                        institution: 'NetBank',
                        merchant_name: 'X Change',
                        qr_code: 'data:image/png;base64,REUSABLE',
                        qr_mode: 'static',
                        transaction_type: 'p2m',
                        embedded_amount: false,
                        provider_generated: true,
                        temporary: false,
                        funding_intent_created: false,
                        automatic_credit_enabled: true,
                        minimum_amount_minor: 100,
                        maximum_amount_minor: 5_000_000,
                        daily_limit_minor: 10_000_000,
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-history.v1',
                    observations: [appliedReceipt],
                    checked_at: '2026-07-24T01:06:00+00:00',
                    balance_changed: true,
                    funding_intent_created: false,
                    sync: {
                        observed: 0,
                        settled: 1,
                        applied: 1,
                        awaiting_approval: 0,
                        suspense: 0,
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-history.v1',
                    observations: [appliedReceipt],
                    checked_at: '2026-07-24T01:07:00+00:00',
                    balance_changed: false,
                    funding_intent_created: false,
                    sync: {
                        observed: 0,
                        settled: 1,
                        applied: 0,
                        awaiting_approval: 0,
                        suspense: 0,
                    },
                }),
            });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_activity: qrFundingActivity(
                    'AF-PENDING123',
                    '₱30.00',
                    'recognized',
                    'Recognized provisionally',
                    { provisional: true },
                ),
                standing_funding_address: automaticAddress,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();
        await wrapper
            .get('[data-testid="check-standing-funding-history"]')
            .trigger('click');
        await nextTick();
        await nextTick();

        expect(wrapper.text()).toContain('AF-PENDING123');
        expect(wrapper.text()).toContain('₱30.00');
        expect(wrapper.text()).toContain('Recognized provisionally');
        expect(wrapper.text()).toContain('provisional');
        expect(wrapper.text()).toContain(
            'New NetBank funding was applied to Client Funds exactly once.',
        );
        expect(routerReloadMock).toHaveBeenCalledOnce();
        expect(routerReloadMock).toHaveBeenCalledWith(expect.objectContaining({
            only: [
                'cockpit_header_read_model',
                'selected_account_funds',
                'funding_read_model',
                'funding_requests',
                'funding_activity',
            ],
        }));

        await wrapper
            .get('[data-testid="check-standing-funding-history"]')
            .trigger('click');
        await nextTick();
        await nextTick();

        expect(wrapper.text()).toContain(
            'Previously applied receipts were not applied again.',
        );
        expect(fetch).toHaveBeenCalledTimes(3);
        expect(routerReloadMock).toHaveBeenCalledOnce();
    });

    it('honors the server cooldown after a rate-limited NetBank check', async () => {
        const automaticAddress = {
            ...standingFundingAvailability,
            exists: true,
            recognition_mode: 'automatic' as const,
            automatic_credit_enabled: true as const,
        };
        const fetch = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({
                    schema: 'x-change.cockpit.standing-funding-address.v1',
                    address: {
                        reference: '01J-STANDING-COOLDOWN',
                        provider: 'netbank',
                        funding_address: '9150012345678901',
                        masked_funding_address: '•••• 678901',
                        purpose: 'account_funding',
                        recognition_mode: 'automatic',
                        status: 'active',
                        currency: 'PHP',
                        institution: 'NetBank',
                        merchant_name: 'X Change',
                        qr_code: 'data:image/png;base64,REUSABLE',
                        qr_mode: 'static',
                        transaction_type: 'p2m',
                        embedded_amount: false,
                        provider_generated: true,
                        temporary: false,
                        funding_intent_created: false,
                        automatic_credit_enabled: true,
                        minimum_amount_minor: 100,
                        maximum_amount_minor: 5_000_000,
                        daily_limit_minor: 10_000_000,
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: false,
                status: 429,
                headers: new Headers({ 'Retry-After': '45' }),
                json: async () => ({
                    message: 'Too Many Attempts.',
                }),
            });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                standing_funding_address: automaticAddress,
            },
        });

        expect(fetch).not.toHaveBeenCalled();
        await wrapper
            .get('[data-testid="open-standing-funding-address"]')
            .trigger('click');
        await flushPromises();
        await wrapper
            .get('[data-testid="check-standing-funding-history"]')
            .trigger('click');
        await nextTick();

        const checkButton = wrapper.get(
            '[data-testid="check-standing-funding-history"]',
        );

        expect(checkButton.attributes('disabled')).toBeDefined();
        expect(checkButton.text()).toBe('Try again in 45s');
        expect(wrapper.text()).toContain(
            'NetBank was checked recently. Wait for the cooldown',
        );

        await checkButton.trigger('click');

        expect(fetch).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });

    it('renders safe empty states when no funding records exist', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    summary: {
                        awaiting_funds: 0,
                        settled_funding: '₱0.00',
                        open_suspense: 0,
                        recovery_outstanding: '₱0.00',
                    },
                    intents: [],
                    suspense_cases: [],
                    approval_queue: [],
                    recovery_holds: [],
                    treasury_positions: [],
                    treasury_portfolio: {
                        ...fundingReadModel.treasury_portfolio,
                        status: 'not_configured',
                        totals: {
                            client_funds_minor: 0,
                            client_funds: '₱0.00',
                            pay_code_reserve_minor: 0,
                            pay_code_reserve: '₱0.00',
                            account_position_minor: 0,
                            account_position: '₱0.00',
                            provider_inventory_minor: null,
                            provider_inventory: null,
                            issuance_capacity_minor: null,
                            issuance_capacity: null,
                        },
                        connections: [],
                    },
                },
            },
        });

        expect(wrapper.text()).toContain('No one-time funding intents');
        expect(
            wrapper.find('[data-testid="funding-exception-controls"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain(
            'No provider Treasury connection is configured.',
        );
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).toContain('Provider Inventory Not available');
        expect(
            wrapper.get('[data-testid="funding-treasury-portfolio"]').text(),
        ).not.toContain('Issuance Capacity');
    });

    it('shows installed providers without exposing exact-amount intake', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    providers: fundingReadModel.providers.map((provider) => ({
                        ...provider,
                        status: 'disabled',
                    })),
                },
            },
        });

        const providerControls = wrapper.get(
            '[data-testid="funding-provider-controls"]',
        );
        expect(providerControls.text()).toContain('NetBank');
        expect(providerControls.text()).toContain('Paynamics');
        expect(wrapper.text()).toContain('2 installed');
        expect(
            wrapper.find('[data-testid="cockpit-funding-submit"]').exists(),
        ).toBe(false);
    });

    it('keeps simulation providers out of operational funding activity', () => {
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: {
                    ...fundingReadModel,
                    providers: [
                        ...fundingReadModel.providers.map((provider) => ({
                            ...provider,
                            status: 'disabled',
                        })),
                        {
                            code: 'qrph_simulator',
                            label: 'QR Ph Simulator',
                            status: 'available',
                            authoritative_verification: true,
                            destination_mode: 'shared',
                            destination_status: 'simulation_only',
                            destination_reference: 'Local simulated clearing',
                            simulation_only: true,
                        },
                    ],
                    intents: [
                        {
                            ...fundingReadModel.intents[0],
                            reference: '01J-SIMULATED-FUNDING',
                            provider: 'qrph_simulator',
                            can_check_provider: false,
                            can_reopen_instructions: false,
                        },
                    ],
                },
            },
        });

        expect(
            wrapper.get('[data-testid="funding-provider-controls"]').text(),
        ).toContain('QR Ph Simulator');
        expect(
            wrapper.get('[data-testid="cockpit-funding-activity"]').text(),
        ).toContain('No one-time funding intents');
        expect(
            wrapper
                .get('[data-testid="cockpit-funding-activity"]')
                .find('[data-testid="check-netbank-01J-SIMULATED-FUNDING"]')
                .exists(),
        ).toBe(false);
    });

    it('runs and steps through the rollback-only QR Ph funding simulation', async () => {
        const fetch = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => fundingSimulationResult,
        });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_simulation: fundingSimulation,
            },
        });

        expect(
            wrapper
                .get('[data-testid="cockpit-qrph-funding-simulation"]')
                .text(),
        ).toContain('No monetary value');
        expect(wrapper.text()).toContain('Simulate a ₱25.00 QR Ph');

        await wrapper
            .get('[data-testid="run-qrph-funding-simulation"]')
            .trigger('click');
        await nextTick();
        await nextTick();

        expect(fetch).toHaveBeenCalledOnce();
        expect(
            wrapper
                .get('[data-testid="qrph-funding-simulation-stepper"]')
                .text(),
        ).toContain('Verified mobile resolves the intended Account');
        expect(wrapper.text()).toContain(
            'Rollback confirmed · one simulated credit',
        );
    });

    it('invokes the package-owned on-demand fixed QR lifecycle from the browser lab', async () => {
        const fetch = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                ...fundingSimulationResult,
                schema: 'x-change.lifecycle.on-demand-fixed-qr-ph.v1',
                scenario: 'on_demand_issuance_fixed_qr_demo',
                mode: 'on_demand_issuance_funding',
            }),
        });
        vi.stubGlobal('fetch', fetch);
        const wrapper = mount(Funding, {
            props: {
                funding_read_model: fundingReadModel,
                funding_simulation: fundingSimulation,
            },
        });

        expect(
            wrapper
                .get('[data-testid="cockpit-qrph-funding-simulation"]')
                .isVisible(),
        ).toBe(false);
        await wrapper
            .get('[data-testid="open-funding-lifecycle-lab"]')
            .trigger('click');
        await nextTick();
        expect(
            wrapper
                .get('[data-testid="open-funding-lifecycle-lab"]')
                .attributes('aria-pressed'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="cockpit-qrph-funding-simulation"]')
                .attributes('style'),
        ).not.toContain('display: none');

        await wrapper
            .get('[data-testid="run-on-demand-fixed-qr-simulation"]')
            .trigger('click');
        await nextTick();

        expect(fetch).toHaveBeenCalledOnce();
        expect(JSON.parse(String(fetch.mock.calls[0]?.[1]?.body))).toEqual({
            scenario: 'on_demand_issuance_fixed_qr_demo',
        });
    });
});
