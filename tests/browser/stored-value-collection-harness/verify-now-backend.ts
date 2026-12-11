import { createApp, h, ref } from 'vue';
import FundingDialog from '../../../resources/js/cockpit/components/CockpitOnDemandIssuanceFundingDialog.vue';
import type { CockpitOnDemandIssuanceFundingProjection } from '../../../resources/js/cockpit/types';

const projection = ref<CockpitOnDemandIssuanceFundingProjection | null>(null);
createApp({
    setup: () => () => projection.value
        ? h(FundingDialog, { open: true, projection: projection.value })
        : h('button', { async onClick() {
            const response = await fetch('/fixture-order', { method: 'POST' });
            projection.value = await response.json();
        } }, 'Pay & Issue'),
}).mount('#app');
