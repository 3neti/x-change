import { computed, onUnmounted, ref } from "vue";
import type { CockpitOnDemandIssuanceFundingProjection } from "../types";

export type ReserveIssuedVoucher = NonNullable<CockpitOnDemandIssuanceFundingProjection["order"]["voucher"]>;

export type ReserveIssuance = {
  reference: string;
  status: "processing" | "needs_review" | "failed" | "issued";
  amount_minor: number;
  currency: string;
  pay_code: string | null;
  submitted_at?: string | null;
  last_checked_at?: string | null;
  status_url: string;
  detail_url: string | null;
  voucher?: ReserveIssuedVoucher;
  check_url?: string | null;
  escrow_check?: { outcome: string; last_checked_at: string | null; evidence_outcome?: string | null } | null;
};

function isIssuance(value: unknown): value is ReserveIssuance {
  if (!value || typeof value !== "object") return false;
  const item = value as Record<string, unknown>;
  return typeof item.reference === "string" && typeof item.status_url === "string" &&
    ["processing", "needs_review", "failed", "issued"].includes(String(item.status));
}

export function useReserveIssuanceProgress(
  indexUrl: string | null | undefined,
  onIssued?: (voucher: ReserveIssuedVoucher) => void,
  csrfHeaders?: () => Record<string, string>,
  onPreparing?: (voucher: ReserveIssuedVoucher) => void,
) {
  const issuance = ref<ReserveIssuance | null>(null);
  const checking = ref(Boolean(indexUrl));
  const error = ref(false);
  const checkingEscrow = ref(false);
  const escrowError = ref(false);
  let requestVersion = 0;
  let timer: ReturnType<typeof setTimeout> | null = null;
  let disposed = false;
  const attemptedEscrowCheck = new Set<string>();
  const announced = new Set<string>();
  const announcedPreparing = new Set<string>();
  const blocking = computed(() => checking.value || error.value ||
    issuance.value?.status === "processing" || issuance.value?.status === "needs_review");

  function accept(value: ReserveIssuance, announce = true): void {
    issuance.value = value;
    if (announce && value.status === "processing" && value.voucher
      && value.voucher.code === value.pay_code && !announcedPreparing.has(value.reference)) {
      announcedPreparing.add(value.reference);
      onPreparing?.(value.voucher);
    }
    if (announce && value.status === "issued" && value.voucher?.code === value.pay_code
      && value.voucher && !announced.has(value.reference)) {
      announced.add(value.reference);
      onIssued?.(value.voucher);
    }
  }

  function schedule(): void {
    if (timer !== null) clearTimeout(timer);
    const current = issuance.value;
    if (disposed || checkingEscrow.value || current?.status !== "processing") return;
    if (csrfHeaders && !current.pay_code && current.check_url && !attemptedEscrowCheck.has(current.reference)) {
      void checkEscrow();
      return;
    }
    timer = setTimeout(() => { void refresh(); }, 5000);
  }

  async function refresh(): Promise<void> {
    if (!issuance.value?.status_url || disposed || checkingEscrow.value) return;
    if (timer !== null) clearTimeout(timer);
    const version = ++requestVersion;
    try {
      const response = await fetch(issuance.value.status_url, { credentials: "same-origin", headers: { Accept: "application/json" } });
      if (!response.ok) throw new Error("Status unavailable");
      const body: unknown = await response.json();
      if (!isIssuance(body) || body.reference !== issuance.value.reference || body.status_url !== issuance.value.status_url) throw new Error("Invalid status");
      if (disposed || version !== requestVersion) return;
      accept(body);
      error.value = false;
    } catch {
      if (disposed || version !== requestVersion) return;
      error.value = true;
    }
    schedule();
  }

  async function checkEscrow(headers = csrfHeaders?.() ?? {}): Promise<void> {
    const current = issuance.value;
    if (current?.status !== "processing" || !current.check_url || checkingEscrow.value || disposed) return;
    attemptedEscrowCheck.add(current.reference);
    if (timer !== null) clearTimeout(timer);
    const version = ++requestVersion;
    checkingEscrow.value = true;
    escrowError.value = false;
    const controller = new AbortController();
    const deadline = setTimeout(() => controller.abort(), 10000);
    try {
      const response = await fetch(current.check_url, {
        method: "POST",
        credentials: "same-origin",
        mode: "same-origin",
        redirect: "error",
        signal: controller.signal,
        headers: { Accept: "application/json", ...headers },
      });
      if (!response.ok) throw new Error("Escrow check unavailable");
      const body: unknown = await response.json();
      if (!isIssuance(body) || body.reference !== current.reference || body.status_url !== current.status_url) {
        throw new Error("Invalid escrow check");
      }
      if (!disposed && version === requestVersion) {
        accept(body);
        error.value = false;
      }
    } catch {
      if (!disposed && version === requestVersion) escrowError.value = true;
    } finally {
      clearTimeout(deadline);
      checkingEscrow.value = false;
      schedule();
    }
  }

  function track(value: ReserveIssuance, announce = true): void {
    if (timer !== null) clearTimeout(timer);
    requestVersion++;
    accept(value, announce);
    error.value = false;
    escrowError.value = false;
    schedule();
  }

  async function startEscrow(url: string, headers: Record<string, string>): Promise<void> {
    const response = await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { Accept: "application/json", ...headers },
    });
    if (!response.ok) throw new Error("Escrow unavailable");
    const result: unknown = await response.json();
    if (!isIssuance(result) || result.status_url !== url) throw new Error("Unexpected escrow status link");
    if (!disposed) track(result);
  }

  async function restore(): Promise<void> {
    if (!indexUrl) return;
    const version = requestVersion;
    checking.value = true;
    try {
      const response = await fetch(indexUrl, { credentials: "same-origin", headers: { Accept: "application/json" } });
      if (!response.ok) throw new Error("Status unavailable");
      const body: unknown = await response.json();
      if (!body || typeof body !== "object" || !Array.isArray((body as { issuances?: unknown }).issuances)) throw new Error("Invalid status list");
      if (disposed || version !== requestVersion) return;
      const items = (body as { issuances: unknown[] }).issuances;
      if (!items.every(isIssuance)) throw new Error("Invalid status list");
      const active = items.find((item) => item.status === "processing" || item.status === "needs_review");
      const latest = active ?? items.find((item) => item.status === "issued");
      if (latest) track(latest, Boolean(active));
      error.value = false;
    } catch {
      if (!disposed && version === requestVersion) error.value = true;
    } finally {
      checking.value = false;
    }
  }

  onUnmounted(() => { disposed = true; if (timer !== null) clearTimeout(timer); });
  return { issuance, checking, error, blocking, track, startEscrow, restore, refresh, checkEscrow, checkingEscrow, escrowError };
}
