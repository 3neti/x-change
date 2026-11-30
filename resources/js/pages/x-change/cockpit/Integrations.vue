<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import CockpitLayout from '../../../cockpit/layouts/CockpitLayout.vue';

type Connection = {
  id: number;
  key: string;
  name: string;
  base_url: string;
  status: string;
  auth_type: string;
  supported_events: string[];
  supported_methods: string[];
  configuration_version: number;
  rotated_at: string | null;
  actions: { suspend: string; revoke: string; test: string };
};

const props = defineProps<{ connections: Connection[]; store_url: string; csrf_token: string; events: string[]; methods: string[]; auth_types: string[] }>();
const form = reactive({ key: '', name: '', base_url: '', auth_type: 'none', secret: '', supported_events: ['payment.collected'], supported_methods: ['POST'] });
const error = ref<string | null>(null);
const showForm = ref(false);
const busy = ref(false);
const canSubmit = computed(() => form.key !== '' && form.name !== '' && form.base_url.startsWith('https://'));

function create(): void {
  if (!canSubmit.value || busy.value) return;
  busy.value = true;
  error.value = null;
  router.post(props.store_url, form, { preserveScroll: true, onError: (errors) => { error.value = Object.values(errors)[0] as string ?? 'Unable to create connection.'; }, onFinish: () => { busy.value = false; showForm.value = false; } });
}

function change(url: string): void { router.post(url, {}, { preserveScroll: true }); }
</script>

<template>
  <CockpitLayout active-navigation="integrations">
    <main class="mx-auto max-w-5xl space-y-6 px-4 py-6">
      <div class="flex items-start justify-between gap-4">
        <div><p class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Account settings</p><h1 class="text-2xl font-semibold">Integrations</h1><p class="mt-1 text-sm text-muted-foreground">Connect verified payment events to systems you control. Secrets are shown only once when entered.</p></div>
        <button class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground" @click="showForm = !showForm">{{ showForm ? 'Cancel' : 'Create connection' }}</button>
      </div>
      <form v-if="showForm" class="grid gap-4 rounded-xl border border-border bg-card p-5 shadow-sm md:grid-cols-2" @submit.prevent="create">
        <label class="grid gap-1 text-sm">Key<input v-model="form.key" class="rounded-md border p-2" placeholder="unosure-prod" /></label>
        <label class="grid gap-1 text-sm">Name<input v-model="form.name" class="rounded-md border p-2" placeholder="UnoSure Production" /></label>
        <label class="grid gap-1 text-sm md:col-span-2">HTTPS endpoint<input v-model="form.base_url" class="rounded-md border p-2" placeholder="https://api.example.com" /></label>
        <label class="grid gap-1 text-sm">Authentication<select v-model="form.auth_type" class="rounded-md border p-2"><option v-for="type in auth_types" :key="type" :value="type">{{ type }}</option></select></label>
        <label class="grid gap-1 text-sm">Secret<input v-model="form.secret" type="password" autocomplete="new-password" class="rounded-md border p-2" /></label>
        <fieldset class="grid gap-2 text-sm md:col-span-2"><legend class="font-medium">Methods</legend><label v-for="method in methods" :key="method" class="inline-flex items-center gap-2 mr-4"><input v-model="form.supported_methods" type="checkbox" :value="method" />{{ method }}</label></fieldset>
        <p v-if="error" class="text-sm text-destructive md:col-span-2">{{ error }}</p>
        <button :disabled="!canSubmit || busy" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground disabled:opacity-50 md:col-span-2">Create connection</button>
      </form>
      <section class="grid gap-4">
        <article v-for="connection in connections" :key="connection.id" class="rounded-xl border border-border bg-card p-5 shadow-sm">
          <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="font-semibold">{{ connection.name }}</h2><p class="text-sm text-muted-foreground">{{ connection.key }} · {{ connection.base_url }}</p></div><span class="rounded-full bg-muted px-3 py-1 text-xs font-semibold uppercase">{{ connection.status }}</span></div>
          <div class="mt-4 flex flex-wrap gap-2 text-xs text-muted-foreground"><span>Payment received</span><span>{{ connection.supported_methods.join(', ') }}</span><span>Version {{ connection.configuration_version }}</span><span>{{ connection.auth_type }}</span></div>
          <div class="mt-4 flex gap-2"><button v-if="connection.status === 'active'" class="rounded-md border px-3 py-2 text-sm" @click="change(connection.actions.test)">Send test event</button><button v-if="connection.status === 'active'" class="rounded-md border px-3 py-2 text-sm" @click="change(connection.actions.suspend)">Suspend</button><button v-if="connection.status !== 'revoked'" class="rounded-md border border-destructive px-3 py-2 text-sm text-destructive" @click="change(connection.actions.revoke)">Revoke</button></div>
        </article>
        <p v-if="connections.length === 0" class="rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground">No connections yet.</p>
      </section>
    </main>
  </CockpitLayout>
</template>
