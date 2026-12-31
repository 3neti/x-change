import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CockpitIssuedPayCodeDialog from '../../../resources/js/cockpit/components/CockpitIssuedPayCodeDialog.vue';
import CockpitQuickGenerateSubmitPanel from '../../../resources/js/cockpit/components/CockpitQuickGenerateSubmitPanel.vue';
import { cockpitQuickGenerateTemplates } from '../../../resources/js/cockpit/quickGenerateDefaults';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: {} }),
    Link: {
        props: ['href'],
        template: '<a :href="href?.url ?? href"><slot /></a>',
    },
    router: {
        reload: vi.fn(),
    },
}));

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('issued Pay Code dialog', () => {
    it('opens the finalized stamp on the original Quick Generate view after sandbox escrow settles', async () => {
        vi.useFakeTimers();
        const url = '/x/cockpit/quick-generate/sandbox-escrow';
        const pending = { reference: 'rsv-fixture', status: 'processing', amount_minor: 3500, currency: 'PHP', pay_code: null, status_url: url, detail_url: null };
        const voucher = {
            code: 'ESC35', amount: 35, currency: 'PHP',
            claim_url: 'https://payout-escrow.test/x/claim/ESC35',
            share_card_url: 'https://payout-escrow.test/x/claim/ESC35/share-card.png',
        };
        const fetchMock = vi.fn(async (target: unknown, options?: RequestInit) => {
            const result = target === url && options?.method === 'POST'
                ? pending
                : target === url ? { ...pending, status: 'issued', pay_code: voucher.code, voucher } : {};
            return { ok: true, json: async () => result };
        });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mount(CockpitQuickGenerateSubmitPanel, {
            props: { templates: cockpitQuickGenerateTemplates, sandboxEscrowUrl: url },
            global: { stubs: { Teleport: true } },
        });
        try {
            const issue = wrapper.get('[data-testid="cockpit-start-sandbox-escrow"]');
            expect(issue.text()).toBe('Issue approved Pay Code from sandbox escrow');
            await issue.trigger('click');
            await flushPromises();
            expect(wrapper.getComponent(CockpitIssuedPayCodeDialog).props('open')).toBe(false);
            await vi.advanceTimersByTimeAsync(5000);
            await flushPromises();
            const dialog = wrapper.getComponent(CockpitIssuedPayCodeDialog);
            expect(dialog.props('open')).toBe(true);
            expect(dialog.props('code')).toBe('ESC35');
            expect(Number(dialog.props('amount'))).toBe(35);
            expect(dialog.props('shareCardUrl')).toBe(voucher.share_card_url);
            expect(fetchMock.mock.calls.filter(([target, options]) => target === url && options?.method === 'POST')).toHaveLength(1);
        } finally {
            wrapper.unmount();
            vi.useRealTimers();
        }
    });

    it('falls back to the Pay Code canvas if the finalized stamp image fails', async () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true, code: 'PAY-1', amount: 35, currency: 'PHP',
                claimOutcome: 'provider_disbursement', voucherType: 'payable',
                shareCardUrl: 'https://example.test/x/claim/PAY-1/share-card.png',
            },
            global: { stubs: { Teleport: true } },
        });
        await wrapper.get('[data-testid="cockpit-issued-pay-code-artifact-image"]').trigger('error');
        expect(wrapper.find('[data-testid="cockpit-issued-pay-code-artifact-image"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="cockpit-pay-code-canvas"]').exists()).toBe(true);
    });
    it('offers a public receipt and professional account handoff', () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'READY-1',
                amount: '25.00',
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                publicReceiptUrl:
                    'https://example.test/x/auto-generate/receipts/ORDER-1?signature=signed',
                publicAccountUrl: '/register',
            },
            global: { stubs: { Teleport: true } },
        });

        expect(
            wrapper
                .get('[data-testid="public-issued-pay-code-receipt-link"]')
                .attributes('href'),
        ).toContain('/receipts/ORDER-1');
        expect(
            wrapper
                .get('[data-testid="public-issued-pay-code-account-link"]')
                .attributes('href'),
        ).toBe('/register');
    });

    it('loads a distinct payer QR for a payable Pay Code', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: vi.fn().mockResolvedValue({
                attempt: {
                    reference: '01PAYMENT',
                    status: 'awaiting_payment',
                    qr_code: {
                        mime_type: 'image/png',
                        base64_payload: 'PAYMENTQR',
                    },
                },
            }),
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAYABLE-7',
                amount: '125.50',
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'payable',
                collectionAttemptUrl:
                    '/x/cockpit/pay-codes/PAYABLE-7/collection-attempts',
                paymentUrl: 'https://example.test/x/pay/PAYABLE-7',
            },
            global: { stubs: { Teleport: true } },
        });

        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-payment-qr"]')
                .attributes('src'),
        ).toBe('data:image/png;base64,PAYMENTQR');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-payment-link"]')
                .attributes('href'),
        ).toBe('https://example.test/x/pay/PAYABLE-7');
        expect(wrapper.text()).toContain('separate from the claim QR');
    });

    it('checks a payable QR payment from the Cockpit session', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                json: vi.fn().mockResolvedValue({
                    attempt: {
                        reference: '01PAYMENT',
                        status: 'awaiting_payment',
                        provider: 'netbank',
                        amount_minor: 12550,
                        currency: 'PHP',
                        expires_at: null,
                        can_check: true,
                        qr_code: {
                            mime_type: 'image/png',
                            base64_payload: 'PAYMENTQR',
                        },
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: true,
                json: vi.fn().mockResolvedValue({
                    attempt: {
                        reference: '01PAYMENT',
                        status: 'settled',
                        provider: 'netbank',
                        amount_minor: 12550,
                        currency: 'PHP',
                        expires_at: null,
                        can_check: false,
                        qr_code: null,
                    },
                    message: 'Payment confirmed.',
                }),
            });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAYABLE-7',
                amount: '125.50',
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'payable',
                collectionAttemptUrl:
                    '/x/cockpit/pay-codes/PAYABLE-7/collection-attempts',
            },
            global: { stubs: { Teleport: true } },
        });

        await flushPromises();
        await wrapper
            .get('[data-testid="cockpit-issued-pay-code-check-payment"]')
            .trigger('click');
        await flushPromises();

        expect(fetchMock.mock.calls[1][0]).toBe(
            '/x/cockpit/pay-codes/PAYABLE-7/payment-attempts/01PAYMENT/checks',
        );
        expect(
            wrapper.get('[data-testid="cockpit-issued-pay-code-payment-check-status"]').text(),
        ).toBe('Payment confirmed.');
        expect(
            wrapper.find('[data-testid="cockpit-issued-pay-code-check-payment"]').exists(),
        ).toBe(false);
    });

    it('retains the QR and public payment fallback when a check is unavailable', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                json: vi.fn().mockResolvedValue({
                    attempt: {
                        reference: '01PAYMENT-UNAVAILABLE',
                        status: 'awaiting_payment',
                        provider: 'netbank',
                        amount_minor: 12550,
                        currency: 'PHP',
                        expires_at: null,
                        can_check: true,
                        qr_code: {
                            mime_type: 'image/png',
                            base64_payload: 'PAYMENTQR',
                        },
                    },
                }),
            })
            .mockResolvedValueOnce({
                ok: false,
                json: vi.fn().mockResolvedValue({}),
            });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAYABLE-8',
                amount: '125.50',
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'payable',
                collectionAttemptUrl:
                    '/x/cockpit/pay-codes/PAYABLE-8/collection-attempts',
                paymentUrl: 'https://example.test/x/pay/PAYABLE-8',
            },
            global: { stubs: { Teleport: true } },
        });

        await flushPromises();
        await wrapper
            .get('[data-testid="cockpit-issued-pay-code-check-payment"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper.find('[data-testid="cockpit-issued-pay-code-payment-qr"]').exists(),
        ).toBe(true);
        expect(
            wrapper.get('[data-testid="cockpit-issued-pay-code-payment-link"]').attributes('href'),
        ).toBe('https://example.test/x/pay/PAYABLE-8');
        expect(
            wrapper.get('[data-testid="cockpit-issued-pay-code-payment-check-status"]').text(),
        ).toContain('temporarily unavailable');
    });

    it('keeps the public payment fallback when QR preparation fails', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: false,
                json: vi.fn().mockResolvedValue({}),
            }),
        );

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'SETTLE-8',
                amount: '80',
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'settlement',
                collectionAttemptUrl:
                    '/x/cockpit/pay-codes/SETTLE-8/collection-attempts',
                paymentUrl: 'https://example.test/x/pay/SETTLE-8',
            },
            global: { stubs: { Teleport: true } },
        });

        await flushPromises();

        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-payment-error"]')
                .text(),
        ).toContain('temporarily unavailable');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-payment-link"]')
                .exists(),
        ).toBe(true);
    });

    it('renders the finalized front and back canvas with safe share fallbacks', async () => {
        const clipboardWrite = vi.fn().mockResolvedValue(undefined);

        vi.stubGlobal('navigator', {
            clipboard: {
                writeText: clipboardWrite,
            },
        });

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-READY-7',
                amount: '125.50',
                currency: 'PHP',
                recipient: '09173011987',
                purpose: 'Family support',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                expiry: '1 day',
                instructionKeys: ['validation.mobile', 'validation.otp'],
                costEstimate: {
                    currency: 'PHP',
                    charges: [
                        {
                            label: 'Pay Code Generation',
                            type: 'generation',
                            price: 12,
                        },
                        {
                            label: 'Selfie Verification',
                            type: 'selfie',
                            price: 5,
                        },
                    ],
                    total: 17,
                },
                claimUrl: 'https://example.test/x/claim/PAY-READY-7/experience',
                detailUrl: '/x/cockpit/pay-codes/PAY-READY-7',
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        expect(wrapper.get('[role="dialog"]').attributes('aria-modal')).toBe(
            'true',
        );
        expect(wrapper.text()).toContain('Pay Code PAY-READY-7 Is Ready');
        expect(
            wrapper
                .find('[data-testid="cockpit-issued-pay-code-payment"]')
                .exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain('Issued Pay Code');
        expect(wrapper.text()).toContain('Final design ready to share.');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-detail"]')
                .attributes('href'),
        ).toBe('/x/cockpit/pay-codes/PAY-READY-7');

        const whatsapp = wrapper
            .get('[data-testid="cockpit-pay-code-share-whatsapp"]')
            .attributes('href');
        const sms = wrapper
            .get('[data-testid="cockpit-pay-code-share-sms"]')
            .attributes('href');
        const email = wrapper
            .get('[data-testid="cockpit-pay-code-share-email"]')
            .attributes('href');

        expect(decodeURIComponent(whatsapp)).toContain(
            'Claim Pay Code || PAY-READY-7 ||',
        );
        expect(decodeURIComponent(whatsapp)).toContain(
            'https://example.test/x/claim/PAY-READY-7/experience',
        );
        expect(wrapper.text()).toContain('Claim this Pay Code');
        expect(wrapper.text()).toContain('PHP 125.50');
        expect(sms).toContain('sms:?body=');
        expect(email).toContain('mailto:?subject=');

        await wrapper
            .get('[data-testid="cockpit-pay-code-canvas-back-button"]')
            .trigger('click');

        expect(
            wrapper
                .get('[data-testid="cockpit-pay-code-canvas-back"]')
                .isVisible(),
        ).toBe(true);
        expect(wrapper.text()).toContain('Issue Cost');
        expect(wrapper.text()).toContain('Pay Code Generation');
        expect(wrapper.text()).toContain('₱12.00');
        expect(wrapper.text()).toContain('Selfie Verification');
        expect(wrapper.text()).toContain('5.00');
        expect(wrapper.text()).toContain('Service & Instruction Fees');
        expect(wrapper.text()).toContain('Pay Code Principal');
        expect(wrapper.text()).toContain('Total Required Now');
        expect(wrapper.text()).toContain('₱17.00');
        expect(wrapper.text()).toContain('₱125.50');
        expect(wrapper.text()).toContain('₱142.50');
        expect(wrapper.text().match(/₱/g) ?? []).toHaveLength(4);

        await wrapper
            .get('[data-testid="cockpit-pay-code-share-copy"]')
            .trigger('click');

        expect(clipboardWrite).toHaveBeenCalledWith(
            'https://example.test/x/claim/PAY-READY-7/experience',
        );
        expect(wrapper.text()).toContain('Copied');
    });

    it('uses native device sharing when the browser supports it', async () => {
        const nativeShare = vi.fn().mockResolvedValue(undefined);

        vi.stubGlobal('navigator', {
            share: nativeShare,
        });

        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'FUND-NATIVE-1',
                amount: 50,
                currency: 'PHP',
                claimOutcome: 'account_funding',
                voucherType: 'redeemable',
                claimUrl:
                    'https://example.test/x/claim/FUND-NATIVE-1/experience',
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        await wrapper
            .get('[data-testid="cockpit-pay-code-share-native"]')
            .trigger('click');

        expect(nativeShare).toHaveBeenCalledWith({
            title: 'Pay Code FUND-NATIVE-1',
            text: expect.stringContaining('Claim Pay Code || FUND-NATIVE-1 ||'),
            url: 'https://example.test/x/claim/FUND-NATIVE-1/experience',
        });
        expect(wrapper.text()).toContain('Add this Pay Code to your Account');
    });

    it('reuses the compact share card without duplicating the QR already shown on the Stamp canvas', () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-COMPACT-1',
                amount: 50,
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                claimUrl:
                    'https://example.test/x/claim/PAY-COMPACT-1/experience',
                claimQr: 'data:image/png;base64,FAKE-QR',
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        const shareCard = wrapper.get(
            '[data-testid="cockpit-pay-code-share-card"]',
        );

        expect(shareCard.attributes('data-variant')).toBe('compact');
        expect(
            shareCard
                .find('[data-testid="cockpit-pay-code-share-qr"]')
                .exists(),
        ).toBe(false);

        const facebook = shareCard
            .get('[data-testid="cockpit-pay-code-share-facebook"]')
            .attributes('href');

        expect(decodeURIComponent(facebook)).toContain(
            'https://example.test/x/claim/PAY-COMPACT-1/experience',
        );

        const download = shareCard.get(
            '[data-testid="cockpit-pay-code-share-download"]',
        );

        expect(download.attributes('href')).toBe(
            'data:image/png;base64,FAKE-QR',
        );
        expect(download.attributes('download')).toBe(
            'pay-code-pay-compact-1.png',
        );
    });

    it('turns the finalized Stamp into a large QR and restores it without closing the dialog', async () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-QR-1',
                amount: 50,
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                claimQr: 'data:image/png;base64,LARGE-QR',
                shareCardUrl:
                    'https://example.test/x/claim/PAY-QR-1/share-card.png',
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        const stampButton = wrapper.get(
            '[data-testid="cockpit-issued-pay-code-artifact-qr-button"]',
        );

        expect(stampButton.element.tagName).toBe('BUTTON');
        expect(stampButton.attributes('aria-pressed')).toBe('false');

        await stampButton.trigger('click');

        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-image"]',
                )
                .attributes('src'),
        ).toBe('data:image/png;base64,LARGE-QR');
        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-button"]',
                )
                .attributes('aria-pressed'),
        ).toBe('true');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-expanded-qr"]')
                .attributes('class'),
        ).toContain('lg:col-span-2');
        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-button"]',
                )
                .attributes('class'),
        ).toContain('justify-center');
        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-image"]',
                )
                .attributes('class'),
        ).toContain('max-w-2xl');
        expect(
            wrapper
                .find('[data-testid="cockpit-issued-pay-code-sharing-sidebar"]')
                .exists(),
        ).toBe(false);
        expect(wrapper.emitted('close')).toBeUndefined();

        await wrapper.get('[role="dialog"]').trigger('keydown.esc');

        expect(
            wrapper
                .find('[data-testid="cockpit-issued-pay-code-expanded-qr"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper
                .find('[data-testid="cockpit-issued-pay-code-artifact-image"]')
                .exists(),
        ).toBe(true);
        expect(
            wrapper
                .find('[data-testid="cockpit-issued-pay-code-sharing-sidebar"]')
                .exists(),
        ).toBe(true);
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('switches the enlarged stamp between direct claim and manual Pay Code entry', async () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'ABCD',
                amount: 50,
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                claimQr: 'data:image/png;base64,DIRECT-LEGACY',
                claimUrl: 'https://example.test/x/claim/ABCD',
                shareCardUrl:
                    'https://example.test/x/claim/ABCD/share-card.png',
                qrArtifacts: {
                    direct_claim: {
                        kind: 'pay_code',
                        destination: 'https://example.test/x/claim/ABCD',
                        image_data_uri: 'data:image/png;base64,DIRECT',
                        title: 'Scan to claim',
                        description: 'Scan to open Pay Code ABCD directly.',
                        identifier: 'ABCD',
                        center_mark: 'pay_code',
                    },
                    claim_entry: {
                        kind: 'claim_entry',
                        destination: 'https://example.test/x/claim',
                        image_data_uri: 'data:image/png;base64,ENTRY',
                        title: 'Enter Pay Code',
                        description:
                            'Scan to open the entry page, then enter ABCD.',
                        identifier: 'ABCD',
                        center_mark: 'pay_code',
                    },
                },
            },
            global: { stubs: { Teleport: true } },
        });

        await wrapper
            .get('[data-testid="cockpit-issued-pay-code-artifact-qr-button"]')
            .trigger('click');

        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-image"]',
                )
                .attributes('src'),
        ).toBe('data:image/png;base64,DIRECT');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-qr-mode-direct"]')
                .attributes('aria-selected'),
        ).toBe('true');
        expect(wrapper.text()).toContain('|| ABCD ||');

        await wrapper
            .get('[data-testid="cockpit-issued-pay-code-qr-mode-entry"]')
            .trigger('click');

        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-image"]',
                )
                .attributes('src'),
        ).toBe('data:image/png;base64,ENTRY');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-qr-mode-entry"]')
                .attributes('aria-selected'),
        ).toBe('true');
        expect(wrapper.text()).toContain(
            'Scan to open the entry page, then enter ABCD.',
        );

        await wrapper.setProps({ open: false });
        await wrapper.setProps({ open: true });
        await wrapper
            .get('[data-testid="cockpit-issued-pay-code-artifact-qr-button"]')
            .trigger('click');

        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-qr-mode-direct"]')
                .attributes('aria-selected'),
        ).toBe('true');
    });

    it('enlarges the QR from the finalized canvas fallback', async () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-CANVAS-QR-1',
                amount: 50,
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                claimQr: 'data:image/png;base64,CANVAS-QR',
                riderStamp: {
                    source: 'default',
                    reference: '',
                    imageUrl: null,
                    title: '',
                    description: '',
                    label: 'Rider Stamp',
                    fit: 'cover',
                    position: 'center',
                    scrim: 18,
                    theme: 'automatic',
                    composition: {
                        artworkSource: 'x_change',
                        artworkTreatment: 'automatic',
                        copySource: 'automatic',
                        showLogo: true,
                        showTagline: true,
                        claimMarker: 'qr',
                        claimMarkerPosition: 'bottom_right',
                        version: 2,
                    },
                    design: {
                        id: 'x-change-default',
                        version: 1,
                    },
                },
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        await wrapper
            .get('[data-testid="cockpit-pay-code-canvas-claim-qr-button"]')
            .trigger('click');

        expect(
            wrapper
                .get(
                    '[data-testid="cockpit-issued-pay-code-expanded-qr-image"]',
                )
                .attributes('src'),
        ).toBe('data:image/png;base64,CANVAS-QR');
    });

    it('preserves explicit rider artwork composition in the finalized canvas', () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-ART-1',
                amount: 50,
                currency: 'PHP',
                purpose: 'Family support',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                hasRiderDesign: true,
                riderDesignSource: 'message',
                riderDesignDocument:
                    '<!doctype html><html><body><h1>Family support</h1></body></html>',
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        expect(
            wrapper
                .find('[data-testid="cockpit-pay-code-canvas-rider-og-design"]')
                .exists(),
        ).toBe(true);
        expect(
            wrapper
                .find('[data-testid="cockpit-pay-code-canvas-purpose"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper
                .find('[data-testid="cockpit-pay-code-canvas-rider-scrim"]')
                .exists(),
        ).toBe(true);
    });

    it('shows quantity math on the finalized Pay Code cost total', async () => {
        const wrapper = mount(CockpitIssuedPayCodeDialog, {
            props: {
                open: true,
                code: 'PAY-BATCH-2',
                amount: 100,
                currency: 'PHP',
                claimOutcome: 'provider_disbursement',
                voucherType: 'redeemable',
                quantity: 2,
                costEstimate: {
                    currency: 'PHP',
                    total: 65.3,
                },
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        await wrapper
            .get('[data-testid="cockpit-pay-code-canvas-back-button"]')
            .trigger('click');

        expect(
            wrapper
                .get('[data-testid="cockpit-pay-code-cost-subtotal"]')
                .text(),
        ).toBe('2 × ₱65.30 = ₱130.60');
        expect(
            wrapper
                .get('[data-testid="cockpit-pay-code-cost-pay-code-value"]')
                .text(),
        ).toBe('₱100.00');
        expect(
            wrapper.get('[data-testid="cockpit-pay-code-cost-total"]').text(),
        ).toBe('₱230.60');
    });

    it('opens the dedicated stamp on submit and changes its funding status after escrow', async () => {
        vi.useFakeTimers();
        const issueUrl = '/x/cockpit/quick-generate';
        const statusUrl = '/reserve/instant';
        const voucher = {
            code: 'DEDICATED-50', amount: 50, currency: 'PHP',
            claim_url: 'https://example.test/x/claim/DEDICATED-50',
            share_card_url: 'https://example.test/x/claim/DEDICATED-50/share-card.png',
        };
        const pending = {
            schema: 'x-change.cockpit.reserve-issuance.v1', reference: 'instant',
            status: 'processing', amount_minor: 5000, currency: 'PHP',
            status_url: statusUrl, detail_url: null, pay_code: voucher.code, voucher,
        };
        const fetchMock = vi.fn(async (url: string) => ({
            ok: true,
            json: async () => url === issueUrl ? pending : { ...pending, status: 'issued' },
        }));
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('crypto', { randomUUID: () => 'dedicated-issuance-fixture' });
        const wrapper = mount(CockpitQuickGenerateSubmitPanel, {
            props: {
                templates: cockpitQuickGenerateTemplates,
                mutationContract: {
                    runtime_enabled: true, route: 'x-change.cockpit.quick-generate.store',
                    route_url: issueUrl, allowed_methods: ['POST'],
                },
            },
            global: { stubs: { Teleport: true } },
        });
        try {
            await wrapper.get('[data-testid="cockpit-quick-generate-submit-panel"]').trigger('submit');
            await flushPromises();
            const dialog = wrapper.get('[data-testid="cockpit-issued-pay-code-dialog"]');
            expect(dialog.text()).toContain('Pay Code DEDICATED-50');
            expect(dialog.text()).toContain('Preparing funds');
            expect(dialog.text()).not.toContain('Is Ready');
            expect(wrapper.get('[data-testid="reserve-issuance-progress"]').text())
                .toContain('will be ready to redeem once escrow is verified');
            expect(fetchMock).toHaveBeenCalledTimes(1);

            await vi.advanceTimersByTimeAsync(5000);
            await flushPromises();
            expect(fetchMock.mock.calls.map(([url]) => url).filter(url => url === issueUrl || url === statusUrl)).toEqual([issueUrl, statusUrl]);
            const activeDialog = wrapper.get('[data-testid="cockpit-issued-pay-code-dialog"]');
            expect(activeDialog.text()).toContain('Pay Code DEDICATED-50 Is Ready');
            expect(activeDialog.text()).not.toContain('Preparing funds');
        } finally {
            wrapper.unmount();
            vi.useRealTimers();
        }
    });

    it('opens automatically with the canonical result after issuance', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: vi.fn().mockResolvedValue({
                status: 'issued',
                result: {
                    code: 'PAY-MODAL-1',
                    amount: 125.5,
                    currency: 'PHP',
                    issue_cost: {
                        currency: 'PHP',
                        charges: [
                            {
                                label: 'Pay Code Generation',
                                type: 'generation',
                                price: 12,
                            },
                        ],
                        total: 12,
                    },
                    links: {
                        redeem: 'https://example.test/x/claim/PAY-MODAL-1/experience',
                        redeem_path: '/x/claim/PAY-MODAL-1/experience',
                        share_card:
                            'https://example.test/x/claim/PAY-MODAL-1/share-card.png',
                        cockpit_detail: '/x/cockpit/pay-codes/PAY-MODAL-1',
                    },
                },
            }),
        });

        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('crypto', {
            randomUUID: () => 'cockpit-issued-dialog-idempotency',
        });

        const wrapper = mount(CockpitQuickGenerateSubmitPanel, {
            props: {
                templates: cockpitQuickGenerateTemplates,
                mutationContract: {
                    runtime_enabled: true,
                    route: 'x-change.cockpit.quick-generate.store',
                    route_url: '/x/cockpit/quick-generate',
                    allowed_methods: ['POST'],
                },
            },
            global: {
                stubs: {
                    Teleport: true,
                },
            },
        });

        await wrapper
            .get('[data-testid="cockpit-quick-generate-submit-panel"]')
            .trigger('submit');
        await Promise.resolve();
        await Promise.resolve();
        await wrapper.vm.$nextTick();

        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-dialog"]')
                .text(),
        ).toContain('Pay Code PAY-MODAL-1 Is Ready');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-dialog"]')
                .text(),
        ).toContain('PHP 125.50');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-detail"]')
                .attributes('href'),
        ).toBe('/x/cockpit/pay-codes/PAY-MODAL-1');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-artifact-image"]')
                .attributes('src'),
        ).toBe('https://example.test/x/claim/PAY-MODAL-1/share-card.png');
        expect(
            wrapper
                .get('[data-testid="cockpit-issued-pay-code-dialog"]')
                .find('[data-testid="cockpit-pay-code-canvas"]')
                .exists(),
        ).toBe(false);
    });
});
