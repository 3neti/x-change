<script setup lang="ts">
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { X } from 'lucide-vue-next';
import { ref } from 'vue';

defineProps<{
    stampUrl: string;
    artworkUrl: string;
}>();

const open = ref(false);
</script>

<template>
    <section data-testid="paid-claim-artwork" class="space-y-2">
        <button
            type="button"
            class="block w-full overflow-hidden rounded-xl border border-border/70 bg-muted/20 text-left shadow-sm transition hover:ring-2 hover:ring-primary/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            aria-label="Open Stamp artwork"
            data-testid="paid-claim-artwork-trigger"
            @click="open = true"
        >
            <img
                :src="stampUrl"
                alt="Pay Code Stamp"
                class="block aspect-[40/21] w-full object-cover"
            >
        </button>

        <Dialog v-model:open="open">
            <DialogContent
                class="h-[100dvh] max-h-[100dvh] w-full max-w-none border-0 bg-black/95 p-0 sm:h-auto sm:max-h-[90dvh] sm:max-w-6xl sm:rounded-xl"
                :show-close-button="false"
                data-testid="paid-claim-artwork-dialog"
            >
                <DialogTitle class="sr-only">Stamp artwork</DialogTitle>
                <button
                    type="button"
                    class="absolute right-4 top-4 z-10 inline-flex h-10 w-10 items-center justify-center rounded-full bg-black/60 text-white shadow-sm transition hover:bg-black/80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
                    aria-label="Close Stamp artwork"
                    data-testid="paid-claim-artwork-close"
                    @click="open = false"
                >
                    <X class="h-5 w-5" />
                </button>
                <div class="flex h-full items-center justify-center p-4 sm:h-auto sm:p-6">
                    <img
                        :src="artworkUrl"
                        alt="Stamp artwork"
                        class="max-h-[calc(100dvh-2rem)] w-full object-contain sm:max-h-[calc(90dvh-3rem)]"
                        data-testid="paid-claim-artwork-image"
                    >
                </div>
            </DialogContent>
        </Dialog>
    </section>
</template>
