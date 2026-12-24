<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import type { ReserveIssuance } from '../composables/useReserveIssuanceProgress';

const props = defineProps<{
  url: string;
  csrf: () => Record<string, string>;
  progress: ReserveIssuance | null;
}>();
const emit = defineEmits<{ track: [issuance: ReserveIssuance] }>();
type Attempt = { order: string; principal_minor: number; fee_minor: number; reference?: string };
const storageKey = 'quick-generate:automatic-escrow:' + props.url;
const amount = ref('');
const fee = ref<number | null>(null);
const attempt = ref<Attempt | null>(null);
const busy = ref(false);
const message = ref('');
const principal = computed(() => /^\d+(\.\d{1,2})?$/.test(amount.value) ? Math.round(Number(amount.value) * 100) : 0);
const money = (minor: number) => (minor / 100).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' });
const issued = computed(() => !!attempt.value?.reference && props.progress?.reference === attempt.value.reference && props.progress?.status === 'issued');
function save(value: Attempt | null) {
  if (value) sessionStorage.setItem(storageKey, JSON.stringify(value));
  else sessionStorage.removeItem(storageKey);
  attempt.value = value;
}
async function quote() {
  clearTimeout(timer);
  if (busy.value || attempt.value) return;
  const requested = principal.value;
  fee.value = null;
  message.value = '';
  if (requested <= 0 || !Number.isSafeInteger(requested)) return;
  busy.value = true;
  try {
    const response = await fetch(props.url.replace(/\/issue$/, '/quote'), {
      method: 'POST', headers: { ...props.csrf(), Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ principal_minor: requested }),
    });
    if (!response.ok) throw new Error();
    const body = await response.json();
    if (requested === principal.value && body.principal_minor === requested && Number.isSafeInteger(body.fee_minor) && body.fee_minor >= 0) fee.value = body.fee_minor;
  } catch {
    message.value = 'Could not get the fee. Check the quote again.';
  } finally { busy.value = false; }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch(amount, () => {
  clearTimeout(timer);
  if (attempt.value) return;
  fee.value = null;
  if (principal.value > 0) timer = setTimeout(quote, 350);
});
onUnmounted(() => clearTimeout(timer));
async function issue() {
  if (busy.value || issued.value || fee.value === null || principal.value <= 0) return;
  busy.value = true;
  message.value = '';
  try {
    const current: Attempt = attempt.value ?? { order: crypto.randomUUID(), principal_minor: principal.value, fee_minor: fee.value };
    save(current);
    const status = new URL(props.url.replace(/\/issue$/, '/status'), window.location.origin);
    status.searchParams.set('order', current.order);
    if (current.reference) status.searchParams.set('reference', current.reference);
    const response = current.reference ? await fetch(status, { headers: { Accept: 'application/json' } }) : await fetch(props.url, {
      method: 'POST', headers: { ...props.csrf(), Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ order: current.order, principal_minor: current.principal_minor, fee_minor: current.fee_minor }),
    });
    if (!current.reference && response.status === 409) {
      const conflict = await response.json();
      if (conflict.code === 'order_terms_conflict') {
        message.value = `${conflict.message} Order reference: ${current.order}`;
        return;
      }
    }
    if (!current.reference && response.status === 422) {
      const reason = (await response.json()).message;
      save(null);
      fee.value = null;
      message.value = reason;
      return;
    }
    if (!response.ok) throw new Error();
    const data = await response.json();
    if (!data.reference || !data.status_url) throw new Error();
    save({ ...current, reference: data.reference });
    emit('track', data);
  } catch {
    message.value = 'Issuance could not be confirmed. Check this same request again.';
  } finally { busy.value = false; }
}
onMounted(() => {
  const saved = sessionStorage.getItem(storageKey);
  if (saved) {
    attempt.value = JSON.parse(saved) as Attempt;
    amount.value = String(attempt.value.principal_minor / 100);
    fee.value = attempt.value.fee_minor;
    if (attempt.value.reference) void issue();
  }
});
function reset() {
  save(null);
  amount.value = '';
  fee.value = null;
  message.value = '';
}
</script>

<template>
  <section class="space-y-2 rounded-md border p-3" @keydown.enter.prevent>
    <label class="block">0068 escrow Pay Code amount (PHP)
      <input v-model="amount" inputmode="decimal" :disabled="busy || !!attempt" class="rounded border px-2 py-1" />
    </label>
    <p>One disbursable Pay Code with selfie and signature. The principal goes to escrow 0019.</p>
    <p v-if="fee !== null">Fee {{ money(fee) }} · Total from Client Funds {{ money(principal + fee) }}</p>
    <button v-if="issued" type="button" class="rounded border px-3 py-2" @click="reset">Start another Pay Code</button>
    <button v-else-if="fee === null" type="button" :disabled="busy || principal <= 0" class="rounded border px-3 py-2" @click="quote">Check fee</button>
    <button v-else type="button" :disabled="busy" class="rounded border px-3 py-2" @click="issue">
      {{ busy ? 'Checking…' : attempt ? 'Check this issuance' : 'Issue Pay Code' }}
    </button>
    <p v-if="message" role="alert">{{ message }}</p>
  </section>
</template>
