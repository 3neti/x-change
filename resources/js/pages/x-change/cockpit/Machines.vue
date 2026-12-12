<script setup lang="ts">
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

function addDevice() {
    form.post(props.store_url, { preserveScroll: true, onSuccess: () => form.reset() });
}
</script>

<template>
    <CockpitLayout>
        <Head title="Machines" />
        <main class="mx-auto max-w-4xl space-y-6 p-4">
            <h1 class="text-2xl font-semibold">Machines</h1>
            <section v-if="devices.some(device => device.enabled)" class="space-y-3 rounded-lg border p-4">
                <h2 class="font-semibold">Add or replace a device</h2>
                <form class="grid gap-3" @submit.prevent="addDevice">
                    <label>Use connection from
                        <select v-model="form.connection_device_id" required class="block w-full rounded border p-2">
                            <option disabled value="">Choose a device</option>
                            <option v-for="device in devices.filter(item => item.enabled)" :key="device.id" :value="String(device.id)">
                                {{ device.connection }} · {{ device.name }} · {{ device.environment }}
                            </option>
                        </select>
                    </label>
                    <label>Device ID <input v-model.trim="form.device_id" maxlength="32" required class="block w-full rounded border p-2" /></label>
                    <label>Nickname <input v-model.trim="form.name" maxlength="100" class="block w-full rounded border p-2" /></label>
                    <p v-if="form.hasErrors" role="alert">{{ Object.values(form.errors).join(' ') }}</p>
                    <button class="justify-self-start rounded border px-3 py-2" type="submit" :disabled="form.processing">Add device</button>
                    <p class="text-sm">For a replacement, add and test the new device before disabling the original.</p>
                </form>
            </section>
            <p v-else>An operator must set up an initial connection before you can add a device.</p>
            <article v-for="device in devices" :key="device.id" class="space-y-2 rounded-lg border p-4">
                <h2 class="font-semibold">{{ device.name }}</h2>
                <p>{{ device.device_id }} · {{ device.connection }} · {{ device.environment }} · {{ device.enabled ? 'Enabled' : 'Disabled' }}</p>
                <p v-if="device.last_request">
                    {{ device.last_request.status }} · {{ device.last_request.order_reference }} ·
                    <time :datetime="device.last_request.at">{{ new Date(device.last_request.at).toLocaleString() }}</time>
                </p>
                <p v-else>No recorded QR request yet</p>
                <button v-if="device.enabled" type="button" class="rounded border px-3 py-2" @click="router.post(device.disable_url, {}, { preserveScroll: true })">
                    Disable device
                </button>
            </article>
        </main>
    </CockpitLayout>
</template>
