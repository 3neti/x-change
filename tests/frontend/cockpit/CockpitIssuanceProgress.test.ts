import { ref } from "vue";
import { balanceVisibilityKey } from "../../../resources/js/cockpit/balanceVisibility";
import { mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import Panel from "../../../resources/js/cockpit/components/CockpitQuickGenerateSubmitPanel.vue";
import FundingDialog from "../../../resources/js/cockpit/components/CockpitOnDemandIssuanceFundingDialog.vue";
import IssuedDialog from "../../../resources/js/cockpit/components/CockpitIssuedPayCodeDialog.vue";
import ProgressCard from "../../../resources/js/cockpit/components/CockpitIssuanceProgressCard.vue";
import { cockpitQuickGenerateTemplates } from "../../../resources/js/cockpit/quickGenerateDefaults";
import { projection } from "./issuanceProjection";
vi.mock("@inertiajs/vue3", () => ({
  Link: { template: "<a><slot /></a>" },
  router: { reload: vi.fn() },
  usePage: () => ({ props: {} }),
}));
const wrappers: ReturnType<typeof mount>[] = [];
beforeEach(() => {
  vi.useFakeTimers();
  sessionStorage.clear();
});
afterEach(() => {
  wrappers.splice(0).forEach((w) => w.unmount());
  vi.useRealTimers();
  vi.restoreAllMocks();
});
function paid() {
  const value = structuredClone(projection);
  value.status = value.order.status = "funded";
  value.monitor.eligible = false;
  value.order.can_cancel = false;
  return value;
}
function issued() {
  const value = paid();
  value.status = value.order.status = "issued";
  value.order.voucher = {
    code: "READY100",
    amount: 100,
    currency: "PHP",
    claim_url: "https://example.test/x/claim/READY100",
    claim_qr: "",
    qr_artifacts: {} as any,
    share_card_url: "",
    detail_url: "/x/cockpit/pay-codes/READY100",
  };
  return value;
}
function panel(activeOrder = paid()) {
  const wrapper = mount(Panel, {
    props: {
      templates: cockpitQuickGenerateTemplates,
      activeOnDemandFundingOrder: activeOrder,
    },
    global: { stubs: { Teleport: true } },
  });
  wrappers.push(wrapper);
  return wrapper;
}
describe("issuance progress presentation", () => {
  it("keeps a dismissed order visible and presents completion without reopening the modal", async () => {
    const fetch = vi.spyOn(globalThis, "fetch").mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => issued(),
    } as Response);
    const wrapper = panel();
    await wrapper
      .get('[data-testid="on-demand-continue-working"]')
      .trigger("click");
    expect(wrapper.findComponent(FundingDialog).props("open")).toBe(false);
    expect(
      wrapper.get('[data-testid="issuance-progress-card"]').text(),
    ).toContain("Payment received");
    await vi.advanceTimersByTimeAsync(10000);
    expect(
      wrapper.get('[data-testid="issuance-progress-card"]').text(),
    ).toContain("Your Pay Code is ready");
    expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(false);
    expect(wrapper.find('[data-testid="issuance-ready-notice"]').exists()).toBe(
      true,
    );
    expect(
      fetch.mock.calls
        .filter(([url]) => String(url).includes("funding-orders"))
        .every(([, init]) => !init?.method),
    ).toBe(true);
    wrapper.findComponent(ProgressCard).vm.$emit("view");
    await wrapper.vm.$nextTick();
    expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(true);
    expect(wrapper.findComponent(IssuedDialog).props("code")).toBe("READY100");
  });
  it("opens the result automatically when the funding modal stays open", async () => {
    vi.spyOn(globalThis, "fetch").mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => issued(),
    } as Response);
    const wrapper = panel();
    await vi.advanceTimersByTimeAsync(10000);
    expect(wrapper.findComponent(FundingDialog).props("open")).toBe(false);
    expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(true);
  });
  it("resumes a dismissed paid order after reload without reopening its modal", async () => {
    sessionStorage.setItem(
      `x-change.issuance-progress:${window.location.pathname}`,
      JSON.stringify({
        reference: "ORDER-1",
        url: projection.actions.show,
        dismissed: true,
      }),
    );
    const wrapper = panel();
    await wrapper.vm.$nextTick();
    expect(wrapper.findComponent(FundingDialog).props("open")).toBe(false);
    expect(
      wrapper.find('[data-testid="issuance-progress-card"]').exists(),
    ).toBe(true);
  });
});

it("preserves batch downloads when background issuance completes", async () => {
  const batch = issued();
  batch.order.voucher = null;
  batch.batch = {
    reference: "BATCH-1",
    status: "issued",
    item_count: 2,
    valid_item_count: 2,
    total_minor: 20000,
    issued_item_count: 2,
    download_url: "/batch/download",
    workspace_url: "/batch",
    detail_url: "/batch/detail",
  };
  vi.spyOn(globalThis, "fetch").mockResolvedValue({
    ok: true,
    status: 200,
    json: async () => batch,
  } as Response);
  const wrapper = panel();
  await wrapper
    .get('[data-testid="on-demand-continue-working"]')
    .trigger("click");
  await vi.advanceTimersByTimeAsync(10000);
  expect(
    wrapper.get('[data-testid="issuance-progress-card"]').text(),
  ).toContain("View batch");
  wrapper.findComponent(ProgressCard).vm.$emit("view");
  await wrapper.vm.$nextTick();
  expect(wrapper.findComponent(FundingDialog).props("open")).toBe(true);
  expect(wrapper.findComponent(FundingDialog).text()).toContain(
    "Download 2 Pay Codes",
  );
});


it("keeps QR Ph selected during real parent-owned status and verification polling", async () => {
  const awaiting = structuredClone(projection);
  awaiting.funding_selector.methods[1].available = true;
  awaiting.funding_selector.methods[1].selectable = true;
  const fetch = vi.spyOn(globalThis, "fetch").mockResolvedValue({ ok: true, status: 200, json: async () => structuredClone(awaiting) } as Response);
  const wrapper = panel(awaiting);
  const qrTab = () => wrapper.get('[data-testid="funding-mode-self_top_up"]');
  await qrTab().trigger("click");
  await vi.advanceTimersByTimeAsync(20000);
  expect(fetch.mock.calls.some(([url]) => url === awaiting.actions.show)).toBe(true);
  expect(fetch.mock.calls.some(([url]) => url === awaiting.actions.verify)).toBe(true);
  expect(qrTab().attributes("aria-selected")).toBe("true");
});

it.each(["credit_missing", "credit_pending"])("opens the escrow stamp after %s clears and refreshes the selected account balance without reloading", async (evidenceOutcome) => {
  const pending = {
    reference: "rsv-1",
    status: "processing",
    submitted_at: "2026-12-22T13:58:38+00:00",
    last_checked_at: "2026-12-22T14:00:23+00:00",
    check_url: "/reserve/rsv-1/check",
    escrow_check: {
      outcome: "awaiting_evidence",
      evidence_outcome: evidenceOutcome,
    },
    amount_minor: 1000,
    currency: "PHP",
    pay_code: null,
    status_url: "/reserve/rsv-1",
    detail_url: null,
  };
  const voucher = { ...issued().order.voucher!, amount: 10 };
  const preflightUrl = "/x/cockpit/quick-generate/funding-preflight";
  let preflightReads = 0;
  let escrowReads = 0;
  let returnFreshBalance!: (value: Response) => void;
  const freshBalance = new Promise<Response>((resolve) => { returnFreshBalance = resolve; });
  const response = (body: unknown) => ({ ok: true, json: async () => body }) as Response;
  const fetch = vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
    if (String(url) === preflightUrl) {
      return ++preflightReads === 1
        ? response({ funding: { available_client_funds_minor: 1649, account_shortfall_minor: 0 } })
        : freshBalance;
    }
    if (String(url) === "/reserve") return response({ issuances: [pending] });
    if (String(url) === pending.status_url) {
      return ++escrowReads === 1
        ? response(pending)
        : response({ ...pending, status: "issued", pay_code: voucher.code, detail_url: voucher.detail_url, voucher });
    }
    return response({});
  });
  const wrapper = mount(Panel, {
    props: { templates: cockpitQuickGenerateTemplates, reserveIssuanceIndexUrl: "/reserve" },
    global: { stubs: { Teleport: true }, provide: { [balanceVisibilityKey as symbol]: ref(true) } },
  });
  wrappers.push(wrapper);
  await wrapper.get('[data-testid="cockpit-quick-generate-primary-amount"]').setValue("10");
  await vi.advanceTimersByTimeAsync(500);
  const progress = wrapper.get('[data-testid="reserve-issuance-progress"]');
  expect(progress.text()).toContain(evidenceOutcome === "credit_pending"
    ? "Debit verified · waiting for bank credit verification"
    : "Transfer submitted · waiting for bank credit verification");
  expect(progress.text()).toContain("Escrow last checked");
  expect(progress.findAll("time").map((time) => time.attributes("datetime")))
    .toEqual([pending.submitted_at, pending.last_checked_at]);
  expect(wrapper.get('[data-testid="cockpit-funding-summary"]').text()).toContain("₱16.49");
  expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(false);

  await vi.advanceTimersByTimeAsync(4500);
  expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(false);

  await vi.advanceTimersByTimeAsync(5000);

  const dialog = wrapper.findComponent(IssuedDialog);
  expect(dialog.props("open")).toBe(true);
  expect(dialog.props("code")).toBe(voucher.code);
  expect(dialog.props("claimUrl")).toBe(voucher.claim_url);
  expect(wrapper.text()).toContain("Checking funding…");
  expect(wrapper.text()).not.toContain("₱16.49");
  returnFreshBalance(response({ funding: { available_client_funds_minor: 149, account_shortfall_minor: 1351 } }));
  await vi.advanceTimersByTimeAsync(0);
  expect(wrapper.get('[data-testid="cockpit-funding-summary"]').text()).toContain("₱1.49");
  expect(wrapper.get('[data-testid="cockpit-funding-summary"]').text()).toContain("₱13.51");
  expect(preflightReads).toBe(2);
  expect(fetch.mock.calls.filter(([url, init]) => String(url) === pending.status_url && !init?.method)).toHaveLength(2);
  expect(fetch.mock.calls.some(([url, init]) => init?.method === "POST" && /check-escrow|confirm-collect/.test(String(url)))).toBe(false);
});

it("checks immediately when polling first discovers the transaction and opens its stamp before a worker tick", async () => {
  const pending = {
    reference: "rsv-existing",
    status: "processing",
    amount_minor: 10000,
    currency: "PHP",
    pay_code: null,
    status_url: "/reserve/rsv-existing",
    check_url: "/reserve/rsv-existing/check-escrow",
    detail_url: null,
  };
  const voucher = issued().order.voucher!;
  const reply = (body: unknown) => ({ ok: true, json: async () => body }) as Response;
  let finishCheck!: (result: Response) => void;
  const check = new Promise<Response>((resolve) => { finishCheck = resolve; });
  const fetch = vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
    if (String(url) === "/reserve") return reply({ issuances: [{ ...pending, check_url: null }] });
    if (String(url) === pending.status_url) return reply(pending);
    if (String(url) === pending.check_url) return check;
    return reply({});
  });
  const wrapper = mount(Panel, {
    props: { templates: cockpitQuickGenerateTemplates, reserveIssuanceIndexUrl: "/reserve" },
    global: { stubs: { Teleport: true } },
  });
  wrappers.push(wrapper);
  await vi.advanceTimersByTimeAsync(0);

  expect(wrapper.find('[data-testid="reserve-escrow-check"]').exists()).toBe(false);
  await vi.advanceTimersByTimeAsync(5000);
  expect(fetch.mock.calls.filter(([url, init]) => url === pending.check_url && init?.method === "POST")).toHaveLength(1);
  expect(wrapper.get('[data-testid="reserve-escrow-check"]').attributes("disabled")).toBeDefined();
  await wrapper.get('[data-testid="reserve-escrow-check"]').trigger("click");
  finishCheck(reply({ ...pending, check_url: null, status: "issued", pay_code: voucher.code, voucher }));
  await vi.advanceTimersByTimeAsync(0);

  expect(fetch.mock.calls.filter(([url]) => url === pending.check_url)).toEqual([
    [pending.check_url, expect.objectContaining({ credentials: "same-origin" })],
  ]);
  expect(wrapper.findComponent(IssuedDialog).props("open")).toBe(true);
  expect(wrapper.findComponent(IssuedDialog).props("code")).toBe(voucher.code);
  expect(wrapper.find('[data-testid="reserve-escrow-check"]').exists()).toBe(false);
});
