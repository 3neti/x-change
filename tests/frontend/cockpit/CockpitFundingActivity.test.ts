import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import CockpitFundingActivity from "../../../resources/js/cockpit/components/CockpitFundingActivity.vue";
import type { CockpitFundingActivityReadModel } from "../../../resources/js/cockpit/types";

const activity: CockpitFundingActivityReadModel = {
  schema: "x-change.cockpit.funding-activity.v1",
  items: [
    {
      key: "standing_receipt:AF-1001",
      source: "standing_funding_receipt",
      reference: "AF-1001",
      display_reference: "AF-1001",
      method: "qr_ph",
      method_label: "QR Ph",
      amount: "₱50.00",
      status: "recognized",
      status_label: "Recognized",
      updated_at: "2026-07-27T10:00:00+08:00",
      timestamps: {
        requested_at: null,
        observed_at: "2026-07-27T09:59:00+08:00",
        recognized_at: "2026-07-27T10:00:00+08:00",
      },
      summary: "NetBank settled",
      action_keys: [],
    },
    {
      key: "request:TRANSFER-1001",
      source: "funding_request",
      reference: "TRANSFER-1001",
      display_reference: "TRANSFER-1001",
      method: "bank_transfer",
      method_label: "Bank Transfer",
      amount: "₱1,005.37",
      status: "awaiting_payment",
      status_label: "Awaiting payment",
      updated_at: "2026-07-27T09:50:00+08:00",
      timestamps: {
        requested_at: "2026-07-27T09:50:00+08:00",
        observed_at: null,
        recognized_at: null,
      },
      summary: "NetBank ••••0019",
      action_keys: ["view_instructions", "check_provider"],
      request_reference: "TRANSFER-1001",
    },
    {
      key: "account_funding_pay_code:01K-FUND-672P",
      source: "system_account_funding_pay_code",
      reference: "01K-FUND-672P",
      display_reference: "FUND-672P",
      method: "pay_code",
      method_label: "Pay Code",
      amount: "₱100.00",
      status: "recognized",
      status_label: "Recognized",
      updated_at: "2026-08-06T10:00:00+08:00",
      timestamps: {
        requested_at: "2026-08-06T09:55:00+08:00",
        observed_at: null,
        recognized_at: "2026-08-06T10:00:00+08:00",
      },
      summary: "Added to Client Funds",
      action_keys: [],
    },
  ],
  filters: [
    { key: "all", label: "All" },
    { key: "qr_ph", label: "QR Ph" },
    { key: "bank_transfer", label: "Bank Transfer" },
    { key: "pay_code", label: "Pay Code" },
    { key: "reviewed_value", label: "Reviewed Value" },
  ],
  redactions: {
    payer_identity_exposed: false,
    provider_transaction_id_exposed: false,
    raw_evidence_exposed: false,
  },
};

describe("Cockpit Funding Activity", () => {
  it("renders one desktop table and one consistent mobile card list", () => {
    const wrapper = mount(CockpitFundingActivity, {
      props: { activity },
    });

    expect(wrapper.text()).toContain("Funding Activity");
    expect(wrapper.findAll("table tbody tr")).toHaveLength(3);
    expect(
      wrapper.get('[data-testid="funding-activity-mobile-list"]').findAll("li"),
    ).toHaveLength(3);
    expect(wrapper.text()).toContain("QR Ph");
    expect(wrapper.text()).toContain("Bank Transfer");
    expect(wrapper.text()).toContain("Recognized");
    expect(wrapper.text()).toContain("Checking NetBank automatically");
    expect(wrapper.text()).toContain("FUND-672P");
  });

  it("shows claimed Account Funding Pay Codes under the Pay Code filter", async () => {
    const wrapper = mount(CockpitFundingActivity, {
      props: { activity },
    });

    await wrapper
      .get('[data-testid="funding-activity-filter-pay_code"]')
      .trigger("click");

    expect(wrapper.findAll("table tbody tr")).toHaveLength(1);
    expect(wrapper.get("table").text()).toContain("FUND-672P");
    expect(wrapper.get("table").text()).toContain("₱100.00");
    expect(wrapper.get("table").text()).toContain("Recognized");
    expect(wrapper.get("table").text()).not.toContain("AF-1001");
    expect(wrapper.get("table").text()).not.toContain("TRANSFER-1001");
  });

  it("filters records and emits method-specific controls", async () => {
    const wrapper = mount(CockpitFundingActivity, {
      props: { activity },
    });

    await wrapper
      .get('[data-testid="funding-activity-filter-bank_transfer"]')
      .trigger("click");

    expect(wrapper.findAll("table tbody tr")).toHaveLength(1);
    expect(wrapper.get("table").text()).toContain("TRANSFER-1001");
    expect(wrapper.get("table").text()).not.toContain("AF-1001");

    await wrapper
      .get(
        '[data-testid="funding-activity-action-check_provider-request:TRANSFER-1001"]',
      )
      .trigger("click");

    expect(wrapper.emitted("checkProvider")?.[0]?.[0]).toMatchObject({
      key: "request:TRANSFER-1001",
      method: "bank_transfer",
    });
  });

  it("shows a stable empty state", () => {
    const wrapper = mount(CockpitFundingActivity, {
      props: {
        activity: {
          ...activity,
          items: [],
        },
      },
    });

    expect(wrapper.text()).toContain("No Funding Activity yet.");
  });

  it("keeps mobile statuses legible and pairs relative time with an absolute tooltip", () => {
    vi.useFakeTimers();
    vi.setSystemTime("2026-08-06T11:00:00+08:00");

    const wrapper = mount(CockpitFundingActivity, {
      props: { activity },
    });
    const card = wrapper.get(
      '[data-testid="funding-activity-card-account_funding_pay_code:01K-FUND-672P"]',
    );
    const status = card.get(
      '[data-testid="funding-activity-mobile-status-account_funding_pay_code:01K-FUND-672P"]',
    );
    const time = card.get("time");

    expect(status.text()).toBe("Recognized");
    expect(status.classes()).toEqual(
      expect.arrayContaining([
        "max-w-28",
        "text-center",
        "break-words",
        "whitespace-normal",
      ]),
    );
    expect(status.classes()).not.toContain("shrink-0");
    expect(time.text()).toBe("1 hour ago");
    expect(time.attributes("datetime")).toBe("2026-08-06T10:00:00+08:00");
    expect(time.attributes("title")).toContain("Aug 6, 2026");

    wrapper.unmount();
    vi.useRealTimers();
  });

  it("shows an actionable provider diagnostic and emits support brief copy", async () => {
    const diagnosticActivity: CockpitFundingActivityReadModel = {
      ...activity,
      items: [
        {
          ...activity.items[1],
          transfer: {
            provider: "netbank",
            target_label: "NetBank ••••0019",
            verification_status: "provider_authentication_failed",
            window: "recent",
            window_label: "Last 10 minutes",
            requested_amount: "₱500.00",
            expected_amount: "₱503.60",
            full_expected_amount_is_credited: true,
            last_checked_at: "2026-08-06T10:00:00+08:00",
            can_check: true,
            provider_authority_required: true,
            diagnostic: {
              reference: "journal:JR-1001",
              operation: "retrieve-vca-transactions",
              http_status: 401,
              classification: "authentication_failed",
              retryable: true,
              occurred_at: "2026-08-06T10:00:00+08:00",
              order_reference: "order-1001",
              intent_reference: "intent-1001",
              user_message: "NetBank authentication is unavailable.",
              support: {
                brief: "Do not pay again.",
                label: "Contact Support",
                href: "mailto:support@example.test",
                do_not_pay: true,
              },
            },
          },
        },
      ],
    };

    const wrapper = mount(CockpitFundingActivity, {
      props: { activity: diagnosticActivity },
    });

    expect(wrapper.text()).toContain("NetBank authentication is unavailable.");
    expect(wrapper.text()).toContain("journal:JR-1001");
    expect(wrapper.text()).toContain("Do not pay again.");
    expect(wrapper.get('a[href="mailto:support@example.test"]').text()).toBe(
      "Contact Support",
    );

    await wrapper
      .get('[data-testid="funding-activity-copy-support-request:TRANSFER-1001"]')
      .trigger("click");

    expect(wrapper.emitted("copySupportBrief")?.[0]?.[0]).toMatchObject({
      key: "request:TRANSFER-1001",
    });
  });
});
