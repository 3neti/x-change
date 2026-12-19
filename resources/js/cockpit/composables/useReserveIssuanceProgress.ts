import { computed, onUnmounted, ref } from "vue";
import type { CockpitOnDemandIssuanceFundingProjection } from "../types";

export type ReserveIssuedVoucher = NonNullable<CockpitOnDemandIssuanceFundingProjection["order"]["voucher"]>;

export type ReserveIssuance = {
  reference: string;
  status: "processing" | "needs_review" | "failed" | "issued";
  amount_minor: number;
  currency: string;
  pay_code: string | null;
  status_url: string;
  detail_url: string | null;
  voucher?: ReserveIssuedVoucher;
};

function isIssuance(value: unknown): value is ReserveIssuance {
  if (!value || typeof value !== "object") return false;
  const item = value as Record<string, unknown>;
  return typeof item.reference === "string" && typeof item.status_url === "string" &&
    ["processing", "needs_review", "failed", "issued"].includes(String(item.status));
}

export function useReserveIssuanceProgress(indexUrl: string | null | undefined, onIssued?: (voucher: ReserveIssuedVoucher) => void) {
  const issuance = ref<ReserveIssuance | null>(null);
  const checking = ref(Boolean(indexUrl));
  const error = ref(false);
  let timer: ReturnType<typeof setTimeout> | null = null;
  let disposed = false;
  const announced = new Set<string>();
  const blocking = computed(() => checking.value || error.value ||
    issuance.value?.status === "processing" || issuance.value?.status === "needs_review");

  function accept(value: ReserveIssuance, announce = true): void {
    issuance.value = value;
    if (announce && value.status === "issued" && value.voucher?.code === value.pay_code
      && value.voucher && !announced.has(value.reference)) {
      announced.add(value.reference);
      onIssued?.(value.voucher);
    }
  }

  function schedule(): void {
    if (!disposed && issuance.value?.status === "processing") {
      timer = setTimeout(() => { void refresh(); }, 5000);
    }
  }

  async function refresh(): Promise<void> {
    if (!issuance.value?.status_url || disposed) return;
    try {
      const response = await fetch(issuance.value.status_url, { credentials: "same-origin", headers: { Accept: "application/json" } });
      if (!response.ok) throw new Error("Status unavailable");
      const body: unknown = await response.json();
      if (!isIssuance(body) || body.reference !== issuance.value.reference || body.status_url !== issuance.value.status_url) throw new Error("Invalid status");
      if (disposed) return;
      accept(body);
      error.value = false;
    } catch {
      error.value = true;
    }
    schedule();
  }

  function track(value: ReserveIssuance, announce = true): void {
    if (timer !== null) clearTimeout(timer);
    accept(value, announce);
    error.value = false;
    schedule();
  }

  async function restore(): Promise<void> {
    if (!indexUrl) return;
    checking.value = true;
    try {
      const response = await fetch(indexUrl, { credentials: "same-origin", headers: { Accept: "application/json" } });
      if (!response.ok) throw new Error("Status unavailable");
      const body: unknown = await response.json();
      if (!body || typeof body !== "object" || !Array.isArray((body as { issuances?: unknown }).issuances)) throw new Error("Invalid status list");
      const items = (body as { issuances: unknown[] }).issuances;
      if (!items.every(isIssuance)) throw new Error("Invalid status list");
      const active = items.find((item) => item.status === "processing" || item.status === "needs_review");
      const latest = active ?? items.find((item) => item.status === "issued");
      if (latest && !disposed) track(latest, Boolean(active));
      error.value = false;
    } catch {
      error.value = true;
    } finally {
      checking.value = false;
    }
  }

  onUnmounted(() => { disposed = true; if (timer !== null) clearTimeout(timer); });
  return { issuance, checking, error, blocking, track, restore, refresh };
}
