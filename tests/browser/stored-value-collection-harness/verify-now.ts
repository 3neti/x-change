import { createApp } from 'vue';
import FundingDialog from '../../../resources/js/cockpit/components/CockpitOnDemandIssuanceFundingDialog.vue';
import { projection } from '../../frontend/cockpit/issuanceProjection';

createApp(FundingDialog, { open: true, projection }).mount('#app');
