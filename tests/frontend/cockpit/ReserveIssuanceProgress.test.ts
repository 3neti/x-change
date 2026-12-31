import { describe, expect, it, vi, afterEach } from "vitest";
import { defineComponent } from "vue";
import { flushPromises, mount } from "@vue/test-utils";
import { useReserveIssuanceProgress } from "../../../resources/js/cockpit/composables/useReserveIssuanceProgress";

const pending = { reference: "rsv-1", status: "processing", amount_minor: 1000, currency: "PHP", pay_code: null, status_url: "/status/1", detail_url: null };

afterEach(() => { vi.unstubAllGlobals(); vi.useRealTimers(); });

function createProgress(onIssued = vi.fn(), onPreparing = vi.fn()) {
  let progress!: ReturnType<typeof useReserveIssuanceProgress>;
  const wrapper = mount(defineComponent({ setup() { progress = useReserveIssuanceProgress("/reserve", onIssued, () => ({ "X-CSRF-TOKEN": "fixture" }), onPreparing); return () => null; } }));
  return { progress, wrapper, onIssued, onPreparing };
}

describe("reserve issuance progress", () => {
  it("announces the stamp immediately and polls for activation without checking the bank", async () => {
    vi.useFakeTimers();
    const voucher = { code: "FIX50", amount: 50, currency: "PHP" };
    const preparing = { ...pending, status: "processing" as const, pay_code: voucher.code, voucher, check_url: "/check" };
    const fetch = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ ...preparing, status: "issued" }) });
    vi.stubGlobal("fetch", fetch);
    const { progress, wrapper, onPreparing, onIssued } = createProgress();

    progress.track(preparing);
    progress.track(preparing);
    expect(onPreparing).toHaveBeenCalledExactlyOnceWith(voucher);
    expect(onIssued).not.toHaveBeenCalled();
    expect(fetch).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(5000);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([pending.status_url]);
    expect(onIssued).toHaveBeenCalledExactlyOnceWith(voucher);
    wrapper.unmount();
  });

  it("restores an existing pending issuance and blocks another request", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => ({ issuances: [pending] }) }));
    const { progress, wrapper } = createProgress();
    await progress.restore();
    expect(progress.issuance.value?.reference).toBe("rsv-1");
    expect(progress.blocking.value).toBe(true);
    wrapper.unmount();
  });

  it("recovers a completed issuance after the response is lost", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => ({ issuances: [{ ...pending, status: "issued", pay_code: "AA317" }] }) }));
    const { progress, wrapper, onIssued } = createProgress();
    await progress.restore();
    expect(onIssued).not.toHaveBeenCalled();
    expect(progress.issuance.value?.pay_code).toBe("AA317");
    expect(progress.blocking.value).toBe(false);
    wrapper.unmount();
  });

  it("keeps polling the tracked issuance when an older restore finishes late", async () => {
    vi.useFakeTimers();
    let resolveIndex!: (response: Response) => void;
    const index = new Promise<Response>((resolve) => { resolveIndex = resolve; });
    const voucher = { code: "FIX45", amount: 45, currency: "PHP" };
    const fetch = vi.fn().mockReturnValueOnce(index).mockResolvedValue({
      ok: true, json: async () => ({ ...pending, status: "issued", pay_code: voucher.code, voucher }),
    });
    vi.stubGlobal("fetch", fetch);
    const { progress, wrapper, onIssued } = createProgress();
    const restoring = progress.restore();
    progress.track({ ...pending, status: "processing" });
    resolveIndex({ ok: true, json: async () => ({ issuances: [
      { ...pending, reference: "historical", status: "issued", pay_code: "OLDER" },
    ] }) } as Response);
    await restoring;
    await vi.advanceTimersByTimeAsync(10000);
    expect(onIssued).toHaveBeenCalledExactlyOnceWith(voucher);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(["/reserve", pending.status_url]);
    wrapper.unmount();
  });

  it("fails closed on a malformed recovery response", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => ({}) }));
    const { progress, wrapper } = createProgress();
    await progress.restore();
    expect(progress.error.value).toBe(true);
    expect(progress.blocking.value).toBe(true);
    wrapper.unmount();
  });

  it("fails closed if recovery cannot be checked", async () => {
    vi.stubGlobal("fetch", vi.fn().mockRejectedValue(new Error("offline")));
    const { progress, wrapper } = createProgress();
    await progress.restore();
    expect(progress.error.value).toBe(true);
    expect(progress.blocking.value).toBe(true);
    wrapper.unmount();
  });

  it("bounds an unanswered automatic check and resumes status polling without repeating the POST", async () => {
    vi.useFakeTimers();
    const eligible = { ...pending, status: "processing" as const, check_url: "/reserve/1/check" };
    const voucher = { code: "FIX25", amount: 25, currency: "PHP" };
    const fetch = vi.fn(async (url: string, init: RequestInit) => {
      if (url === eligible.check_url) {
        expect(init.headers).toMatchObject({ "X-CSRF-TOKEN": "fixture" });
        return new Promise<Response>((_, reject) => {
          init.signal!.addEventListener("abort", () => reject(new Error("deadline")));
        });
      }
      return { ok: true, json: async () => eligible };
    });
    vi.stubGlobal("fetch", fetch);
    const { progress, wrapper, onIssued } = createProgress();
    progress.track(eligible);
    await progress.checkEscrow();
    await vi.advanceTimersByTimeAsync(10000);
    expect(progress.escrowError.value).toBe(true);
    expect(onIssued).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(5000);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([eligible.check_url, eligible.status_url]);

    fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ ...eligible, status: "issued", pay_code: voucher.code, voucher }) });
    await progress.checkEscrow();
    expect(onIssued).toHaveBeenCalledExactlyOnceWith(voucher);
    wrapper.unmount();
  });

  it("starts the sandbox allocation once and passes the settled voucher to the stamp callback", async () => {
    vi.useFakeTimers();
    const url = "/x/cockpit/quick-generate/sandbox-escrow";
    const initial = { ...pending, amount_minor: 2500, status_url: url };
    const voucher = { code: "ESC25", amount: 25, currency: "PHP", claim_url: "https://payout-escrow.test/x/claim/ESC25", share_card_url: "https://payout-escrow.test/stamp/ESC25" };
    const issued = { ...initial, status: "issued", pay_code: voucher.code, voucher };
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => initial })
      .mockResolvedValue({ ok: true, json: async () => issued });
    vi.stubGlobal("fetch", fetchMock);
    const { progress, wrapper, onIssued } = createProgress();
    await progress.startEscrow(url, { "X-CSRF-TOKEN": "fixture" });
    expect(onIssued).not.toHaveBeenCalled();
    expect(fetchMock.mock.calls[0][1].method).toBe("POST");
    await vi.advanceTimersByTimeAsync(5000);
    await flushPromises();
    expect(onIssued).toHaveBeenCalledExactlyOnceWith(voucher);
    await progress.refresh();
    expect(onIssued).toHaveBeenCalledOnce();
    expect(fetchMock.mock.calls.slice(1).every(([, options]) => options.method === undefined)).toBe(true);
    wrapper.unmount();
  });

  it("checks a pending request and shows the issued code without submitting again", async () => {
    vi.useFakeTimers();
    const voucher = { code: "AA317", amount: 10, currency: "PHP", claim_url: "/claim/AA317", share_card_url: "/stamp/AA317" };
    const issued = { ...pending, status: "issued", pay_code: voucher.code, detail_url: "/detail", voucher };
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => issued });
    vi.stubGlobal("fetch", fetchMock);
    const { progress, wrapper, onIssued } = createProgress();
    progress.checking.value = false;
    progress.track(pending as Parameters<typeof progress.track>[0]);
    await vi.advanceTimersByTimeAsync(5000);
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledOnce();
    expect(onIssued).toHaveBeenCalledExactlyOnceWith(voucher);
    await progress.refresh();
    expect(onIssued).toHaveBeenCalledOnce();
    expect(progress.issuance.value?.pay_code).toBe("AA317");
    expect(progress.blocking.value).toBe(false);
    wrapper.unmount();
  });
});
