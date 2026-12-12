<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import CockpitLayout from '@/cockpit/layouts/CockpitLayout.vue';

type Device = {
    id: number;
    device_id: string;
    environment: string;
    name: string;
    enabled: boolean;
    connection: string;
    disable_url: string;
    last_request: { at: string; order_reference: string; status: string } | null;
};

const props = defineProps<{ devices: Device[]; store_url: string }>();
const form = useForm({ connection_device_id: '', device_id: '', name: '' });

const connections = computed(() => props.devices.filter(device => device.enabled));
const showForm = ref(false);
const replacement = ref<Device | null>(null);
const pendingDisable = ref<Device | null>(null);
const disabling = ref(false);

function connectionLabel(device: Device) {
    return `${device.connection} · ${device.environment} · ${device.name}`;
}

function openForm(device: Device | null = null) {
    replacement.value = device;
    form.reset();
    form.clearErrors();
    const connection = device
        ? connections.value.find(option => option.id === device.id)
        : connections.value.length === 1 ? connections.value[0] : undefined;
    form.connection_device_id = connection ? String(connection.id) : '';
    showForm.value = true;
}

function addDevice() {
    form.post(props.store_url, { preserveScroll: true, onSuccess: () => {
        showForm.value = false;
        form.reset();
    } });
}

function disableDevice() {
    if (!pendingDisable.value || disabling.value) return;

    disabling.value = true;
    router.post(pendingDisable.value.disable_url, {}, {
        preserveScroll: true,
        onSuccess: () => { pendingDisable.value = null; },
        onFinish: () => { disabling.value = false; },
    });
}
</script>

<template>
    <CockpitLayout>
        <Head title="Machines" />
        <main class="mx-auto max-w-6xl space-y-5 p-4">
            <header class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-2xl font-semibold">Machines</h1>
                <button type="button" class="rounded-md bg-primary px-4 py-2 text-primary-foreground disabled:opacity-50"
                    :disabled="connections.length === 0 || form.processing" @click="openForm()">Add device</button>
            </header>
            <p v-if="connections.length === 0">Ask an operator to set up your first connection before adding a device.</p>

            <section v-if="showForm" class="space-y-3 rounded-lg border p-4" aria-labelledby="device-form-heading">
                <h2 id="device-form-heading" class="font-semibold">{{ replacement ? 'Replace device' : 'Add device' }}</h2>
                <p v-if="replacement" class="text-sm">Verify the new device with one unpaid QR request before disabling {{ replacement.name }}.</p>
                <form class="grid gap-3 sm:max-w-md" @submit.prevent="addDevice">
                    <label>Connection
                        <select v-model="form.connection_device_id" required class="block w-full rounded border bg-background p-2">
                            <option disabled value="">Choose a connection</option>
                            <option v-for="connection in connections" :key="connection.id" :value="String(connection.id)">
                                {{ connectionLabel(connection) }}
                            </option>
                        </select>
                    </label>
                    <label>Device ID <input v-model.trim="form.device_id" maxlength="32" required class="block w-full rounded border p-2" /></label>
                    <label>Nickname (optional) <input v-model.trim="form.name" maxlength="100" class="block w-full rounded border p-2" /></label>
                    <p v-if="form.hasErrors" role="alert">{{ Object.values(form.errors).join(' ') }}</p>
                    <div class="flex gap-2">
                        <button class="rounded border px-3 py-2" type="submit" :disabled="form.processing">Save device</button>
                        <button class="rounded border px-3 py-2" type="button" :disabled="form.processing" @click="showForm = false">Cancel</button>
                    </div>
                </form>
            </section>

            <section v-if="pendingDisable" class="space-y-3 rounded-lg border p-4" aria-labelledby="disable-device-heading">
                <h2 id="disable-device-heading" class="font-semibold">Disable {{ pendingDisable.name }}?</h2>
                <p class="text-sm">This device will stop accepting new QR requests.</p>
                <div class="flex gap-2">
                    <button type="button" class="rounded border px-3 py-2" :disabled="disabling" @click="disableDevice">Confirm disable</button>
                    <button type="button" class="rounded border px-3 py-2" :disabled="disabling" @click="pendingDisable = null">Cancel</button>
                </div>
            </section>

            <div v-if="devices.length" class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm" aria-label="Registered devices">
                    <thead class="bg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3">Device</th>
                            <th scope="col" class="px-4 py-3">Connection</th>
                            <th scope="col" class="px-4 py-3">Status</th>
                            <th scope="col" class="px-4 py-3">Last QR request</th>
                            <th scope="col" class="px-4 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="device in devices" :key="device.id" class="border-t align-top">
                            <th scope="row" class="px-4 py-3 text-left">
                                {{ device.name }}
                                <span v-if="device.name !== device.device_id" class="block font-normal text-muted-foreground">{{ device.device_id }}</span>
                            </th>
                            <td class="px-4 py-3">{{ device.connection }}<span class="block text-muted-foreground">{{ device.environment }}</span></td>
                            <td class="px-4 py-3">{{ device.enabled ? 'Enabled' : 'Disabled' }}</td>
                            <td class="px-4 py-3">
                                <template v-if="device.last_request">
                                    {{ device.last_request.status }}
                                    <time class="block whitespace-nowrap text-muted-foreground" :datetime="device.last_request.at">{{ new Date(device.last_request.at).toLocaleString() }}</time>
                                    <span v-if="device.last_request.order_reference" class="block text-muted-foreground">{{ device.last_request.order_reference }}</span>
                                </template>
                                <span v-else class="text-muted-foreground">No requests yet</span>
                            </td>
                            <td class="px-4 py-3">
                                <details v-if="device.enabled">
                                    <summary class="cursor-pointer" :aria-label="`Manage ${device.name}`">Manage</summary>
                                    <div class="mt-2 grid justify-items-start gap-2">
                                        <button type="button" :disabled="form.processing" @click="openForm(device)">Replace</button>
                                        <button type="button" :disabled="disabling" @click="pendingDisable = device">Disable</button>
                                    </div>
                                </details>
                                <span v-else aria-label="No actions">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="rounded-lg border p-4 text-muted-foreground">No devices yet.</p>
        </main>
    </CockpitLayout>
</template>
