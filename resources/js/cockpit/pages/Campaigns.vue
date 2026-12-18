<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import {
    BriefcaseBusiness,
    ClipboardList,
    Copy,
    FileSpreadsheet,
    Globe2,
    HandCoins,
    HeartPulse,
    Link2,
    LockKeyhole,
    PauseCircle,
    PlayCircle,
    Plus,
    QrCode,
    RotateCcw,
    Send,
    Trash2,
    Upload,
    Users,
    X,
} from 'lucide-vue-next';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { show as showScenarioRunner } from '@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitLeadCampaignScenarioRunnerController';
import { show as showCommercialPayCodeScenarioRunner } from '@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitCommercialPayCodeScenarioRunnerController';
import showPolicyLifecycle from '@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitCampaignPolicyLifecyclePageController';
import { destroy, show, store } from '@/routes/x-change/cockpit/campaigns';
import authorizations from '@/routes/x-change/cockpit/campaigns/authorizations';
import { store as storeIntake } from '@/routes/x-change/cockpit/campaigns/intakes';
import CockpitCampaignIntakeDialog from '../components/CockpitCampaignIntakeDialog.vue';
import CockpitCampaignWorkflowDraftEditor, {
    type CampaignWorkflowDraftCatalog,
} from '../components/CockpitCampaignWorkflowDraftEditor.vue';
import CockpitCampaignEndpointStamp from '../components/CockpitCampaignEndpointStamp.vue';
import CockpitCampaignPaymentQrStamp from '../components/CockpitCampaignPaymentQrStamp.vue';
import CockpitLayout from '../layouts/CockpitLayout.vue';
import { formatAbsoluteTime, formatRelativeTime } from '../utils/dateTime';
import type { CockpitHeaderPageProps } from '../types';

type CampaignWorksheet = {
    reference: string;
    profile: 'payroll' | 'assistance' | 'gaming';
    name: string;
    currency: string;
    status: string;
    fulfillment_mode: string;
    delivery_plan: string[];
    beneficiary_count: number;
    principal_minor: number;
    updated_at: string | null;
};

type CampaignUsageProfile = {
    key: string;
    label: string;
    description: string;
    entry_point: string;
    person_type: string;
    pay_code_generation: string;
    default_capabilities: string[];
};

type CampaignEndpointCapability = {
    key: string;
    label: string;
};

type CampaignPayCodeTemplate = {
    id: number;
    reference: string;
    name: string;
    description: string | null;
    amount_minor: number;
    currency: string;
    flow_type: string;
    input_fields: string[];
};

type EndpointCampaign = {
    reference: string;
    title: string;
    description: string | null;
    status: string;
    merchant_display_name: string;
    merchant_slug: string;
    endpoint_slug: string;
    created_at: string | null;
    updated_at: string | null;
    public_url: string;
    qr_data_uri: string | null;
    usage_count: number;
    starts_limit: number | null;
    last_started_at: string | null;
    expires_at: string | null;
    usage_key: string;
    usage_label: string;
    capabilities: string[];
    availability: Record<string, unknown>;
    availability_state?: {
        key: string;
        label: string;
        reason: string | null;
    };
    limits: Record<string, unknown>;
    creator?: {
        name: string;
        type: string;
    };
    progress?: {
        started: number;
        completed: number;
        in_progress: number;
        source: string;
    };
    collection_payments?: Array<{
        reference: string;
        amount_minor: number;
        recognized_at: string;
        participant_name: string | null;
        shirt_claim?: boolean;
        claim_url?: string | null;
        claim_link_pending?: boolean;
        claim_delivery?: 'automatic_sms' | 'share_only';
        shirt_answers?: { color: string; size: string; remarks: string } | null;
        pay_code?: string | null;
        pay_code_url?: string | null;
        claimed?: boolean;
        sms_status?: string | null;
        assign_url: string;
    }> | null;
    payment_progress?: {
        product_key: 'aui_demo_policy' | 'medicard_demo_benefit';
        summary_label: string;
        paid_leads: number;
        received_amounts: { currency: string; amount_minor: number }[];
        details_submitted: number;
        demo_summaries_ready: number;
        awaiting_claim: number;
        awaiting_invitation: number;
    } | null;
    payment_attention?: {
        count: number;
        status: 'needs_attention';
        label: string;
        latest_reason: string | null;
        latest_opened_at: string | null;
    } | null;
    entry_mode: 'pay_code_on_open' | 'reusable_payment_qr';
    payment_qr?: {
        reference: string;
        amount_mode: 'fixed' | 'open';
        fixed_amount_minor: number | null;
        currency: string;
        qr_data_uri: string | null;
        generated_at: string | null;
    } | null;
    payment_monitoring?: {
        status: 'live' | 'paused' | 'needs_attention' | 'unavailable';
        control_mode: 'live' | 'paused';
        generation: number;
        last_checked_at: string | null;
        eligibility_reason: string | null;
        runtime_mode: string;
        schedule_enabled: boolean;
    } | null;
    actions?: {
        template_update_url: string;
        pause_url: string;
        resume_url: string;
        payment_qr_provision_url: string;
        payment_monitoring_url: string;
    };
    template: {
        id: number;
        reference: string;
        name: string;
        version_id: string | null;
        amount_minor: number;
        currency: string;
    } | null;
};

type CampaignsPageProps = CockpitHeaderPageProps & {
    application_journey?: { key: string; label: string } | null;
    worksheets: CampaignWorksheet[];
    active_intake?: Record<string, unknown>;
    campaign_usage_profiles?: CampaignUsageProfile[];
    endpoint_capabilities?: CampaignEndpointCapability[];
    pay_code_templates?: CampaignPayCodeTemplate[];
    endpoint_campaigns?: EndpointCampaign[];
    workflow_drafts?: CampaignWorkflowDraftCatalog;
    commercial_pay_code_scenario_runner_enabled?: boolean;
    endpoint_campaign_form?: {
        action_url: string;
        default_timezone: string;
        shirt_claim_enabled?: boolean;
    };
};

const props = defineProps<CampaignsPageProps>();

type CampaignFlavor = CampaignWorksheet['profile'] | 'endpoints';

const campaignFlavors: CampaignFlavor[] = [
    'payroll',
    'assistance',
    'gaming',
    'endpoints',
];
function flavorForJourney(journeyKey?: string): CampaignFlavor {
    if (journeyKey === 'ayuda_payout') {
        return 'assistance';
    }
    if (journeyKey === 'gaming_payout') {
        return 'gaming';
    }

    if (
        ['campaign_distribution', 'campaign_activity', 'lead_capture',
            'lead_activity', 'product_enrollment', 'enrollment_activity'].includes(journeyKey ?? '')
    ) {
        return 'endpoints';
    }

    return 'payroll';
}

function usageForJourney(journeyKey?: string): string | null {
    if (journeyKey === 'campaign_distribution') {
        return 'promo';
    }

    if (journeyKey === 'lead_capture') {
        return 'lead';
    }

    return null;
}

const activeFlavor = ref<CampaignFlavor>(flavorForJourney(props.application_journey?.key));
const flavorCopy: Record<
    CampaignFlavor,
    {
        eyebrow: string;
        title: string;
        description: string;
        listTitle: string;
        people: string;
        person: string;
        total: string;
        emptyTitle: string;
        emptyDescription: string;
        importTitle: string;
        importDescription: string;
        emptyBatchTitle: string;
        namePlaceholder: string;
    }
> = {
    payroll: {
        eyebrow: 'Payroll',
        title: 'Payroll Payouts',
        description: 'Prepare and approve net-pay payouts for your team.',
        listTitle: 'Payroll Runs',
        people: 'Employees',
        person: 'employee',
        total: 'Net Payroll',
        emptyTitle: 'No payroll runs yet',
        emptyDescription:
            'Upload an employee list or start an empty payroll run.',
        importTitle: 'Upload Payroll List',
        importDescription:
            'Add CSV or XLSX employee data, or paste copied rows. Review everything before creating the run.',
        emptyBatchTitle: 'Start Empty Payroll',
        namePlaceholder: 'August payroll',
    },
    assistance: {
        eyebrow: 'Ayuda',
        title: 'Ayuda Distribution',
        description:
            'Prepare and approve assistance for eligible beneficiaries.',
        listTitle: 'Distribution Batches',
        people: 'Beneficiaries',
        person: 'beneficiary',
        total: 'Assistance',
        emptyTitle: 'No ayuda batches yet',
        emptyDescription:
            'Upload a beneficiary list or start an empty distribution batch.',
        importTitle: 'Upload Beneficiary List',
        importDescription:
            'Add CSV or XLSX beneficiary data, or paste copied rows. Review everything before creating the batch.',
        emptyBatchTitle: 'Start Empty Distribution',
        namePlaceholder: 'August assistance',
    },
    gaming: {
        eyebrow: 'Gaming',
        title: 'Gaming Payouts',
        description: 'Prepare beneficiary payouts for a completed game or event.',
        listTitle: 'Payout Batches',
        people: 'Recipients',
        person: 'recipient',
        total: 'Payout Total',
        emptyTitle: 'No gaming payouts yet',
        emptyDescription: 'Upload a recipient list or start an empty gaming payout.',
        importTitle: 'Upload Payout List',
        importDescription: 'Add CSV or XLSX payout rows, then review every recipient and amount.',
        emptyBatchTitle: 'Start Gaming Payout',
        namePlaceholder: 'October event payouts',
    },
    endpoints: {
        eyebrow: 'Endpoints',
        title: 'Endpoint Campaigns',
        description:
            'Turn an existing Pay Code template into a public QR or link that generates a fresh Pay Code when opened.',
        listTitle: 'Public Endpoints',
        people: 'Starts',
        person: 'participant',
        total: 'Exposure',
        emptyTitle: 'No endpoint campaigns yet',
        emptyDescription:
            'Create a public campaign link from a Pay Code template.',
        importTitle: 'Create Endpoint Campaign',
        importDescription:
            'Select a reusable Pay Code template, choose usage, and publish a governed QR/link endpoint.',
        emptyBatchTitle: 'Create Endpoint Campaign',
        namePlaceholder: 'Insurance application',
    },
};
const activeCopy = computed(() => flavorCopy[activeFlavor.value]);
const visibleWorksheets = computed(() =>
    activeFlavor.value === 'endpoints'
        ? []
        : props.worksheets.filter(
              (worksheet) => worksheet.profile === activeFlavor.value,
          ),
);
const visiblePeopleCount = computed(() =>
    visibleWorksheets.value.reduce(
        (total, worksheet) => total + worksheet.beneficiary_count,
        0,
    ),
);

const form = useForm({
    name: '',
    event_reference: '',
    profile: 'payroll',
    fulfillment_mode: 'pay_code_distribution',
    delivery_plan: ['csv'],
});
const usageProfiles = computed<CampaignUsageProfile[]>(
    () => props.campaign_usage_profiles ?? [],
);
const endpointCapabilities = computed<CampaignEndpointCapability[]>(
    () => props.endpoint_capabilities ?? [],
);
const payCodeTemplates = computed<CampaignPayCodeTemplate[]>(
    () => props.pay_code_templates ?? [],
);
const endpointCampaigns = computed<EndpointCampaign[]>(
    () => props.endpoint_campaigns ?? [],
);
const initialEndpointUsage =
    usageProfiles.value.find(
        (profile) => profile.key === usageForJourney(props.application_journey?.key),
    ) ?? usageProfiles.value[0];
const endpointForm = useForm({
    title: '',
    description: '',
    usage_key: initialEndpointUsage?.key ?? 'lead',
    capabilities: initialEndpointUsage?.default_capabilities ?? [],
    pay_code_template_id: payCodeTemplates.value[0]?.id ?? null,
    endpoint_slug: '',
    collection_amount: '',
    claim_delivery: '',
    settlement_pay_code: null as true | null,
    settlement_destination: '',
    qr_merchant_name: '',
    shirt_colors: '',
    shirt_sizes: '',
    shirt_default_color: '',
    shirt_default_size: '',
    starts_limit: null as number | null,
    budget_cap_minor: null as number | null,
    starts_at: '',
    expires_at: '',
    daily_window_start: '',
    daily_window_end: '',
    timezone:
        props.endpoint_campaign_form?.default_timezone ??
        Intl.DateTimeFormat().resolvedOptions().timeZone ??
        'UTC',
});
const deleteForm = useForm({});
const authorizationForm = useForm({ approval_mode: 'direct' });
const endpointStatusForm = useForm({});
const endpointTemplateForm = useForm({
    pay_code_template_id: null as number | null,
});
const endpointPaymentQrForm = useForm({});
const paymentMonitoringForm = useForm({
    mode: 'paused' as 'live' | 'paused',
    expected_generation: 0,
    reason: '',
});
const paymentMonitoringErrors = computed(() => paymentMonitoringForm.errors as Record<string, string | undefined>);
const authorizingWorksheet = ref<string | null>(null);
const intakeForm = useForm<{ file: File | null }>({ file: null });
const intakeFileInput = ref<HTMLInputElement | null>(null);
const intakeDragDepth = ref(0);
const isDraggingIntake = ref(false);
const intakeFileError = ref<string | null>(null);
const selectedEndpointStamp = ref<EndpointCampaign | null>(null);
const selectedPaymentQrStamp = ref<EndpointCampaign | null>(null);
const selectedMonitoringCampaign = ref<EndpointCampaign | null>(null);
const endpointTemplateSelections = ref<Record<string, number | null>>({});
const endpointDialog = ref<HTMLElement | null>(null);
let endpointReturnFocus: HTMLElement | null = null;

watch(activeFlavor, (profile) => {
    if (profile !== 'endpoints') {
        form.profile = profile;
    }
});

watch(
    () => props.application_journey?.key,
    (journeyKey) => {
        activeFlavor.value = flavorForJourney(journeyKey);
        const usage = usageForJourney(journeyKey);
        if (usage && usageProfiles.value.some((profile) => profile.key === usage)) {
            endpointForm.usage_key = usage;
        }
    },
);

watch(
    () => endpointForm.usage_key,
    (usageKey) => {
        const profile = usageProfiles.value.find(
            (candidate) => candidate.key === usageKey,
        );

        endpointForm.capabilities = profile?.default_capabilities ?? [];
    },
);

watch(payCodeTemplates, (templates) => {
    if (endpointForm.pay_code_template_id === null && templates.length > 0) {
        endpointForm.pay_code_template_id = templates[0].id;
    }
});

function uploadIntake(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';

    if (!file) {
        return;
    }

    submitIntakeFile(file);
}

function submitIntakeFile(file: File): void {
    intakeFileError.value = null;
    intakeForm.clearErrors('file');

    if (!/\.(csv|xlsx)$/i.test(file.name)) {
        intakeFileError.value = 'Choose a CSV or XLSX file.';

        return;
    }

    intakeForm.file = file;
    intakeForm.post(storeIntake().url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => intakeForm.reset('file'),
    });
}

function openIntakeFilePicker(): void {
    if (!intakeForm.processing) {
        intakeFileInput.value?.click();
    }
}

function focusIntakeDropZone(event: MouseEvent): void {
    if (!intakeForm.processing) {
        (event.currentTarget as HTMLElement).focus();
    }
}

function beginIntakeDrag(): void {
    if (intakeForm.processing) {
        return;
    }

    intakeDragDepth.value += 1;
    isDraggingIntake.value = true;
}

function endIntakeDrag(): void {
    intakeDragDepth.value = Math.max(0, intakeDragDepth.value - 1);

    if (intakeDragDepth.value === 0) {
        isDraggingIntake.value = false;
    }
}

function submitPastedIntake(text: string): void {
    const csv = text.trim();

    if (csv === '' || !csv.includes('\n')) {
        intakeFileError.value =
            'Paste rows with a header and at least one recipient.';

        return;
    }

    submitIntakeFile(
        new File([`${csv}\n`], 'pasted-recipients.csv', {
            type: 'text/csv',
        }),
    );
}

function pasteIntake(event: ClipboardEvent): void {
    if (intakeForm.processing) {
        return;
    }

    submitPastedIntake(event.clipboardData?.getData('text/plain') ?? '');
}

function isEditablePasteTarget(target: EventTarget | null): boolean {
    return (
        target instanceof Element &&
        target.closest(
            'input, textarea, select, [contenteditable="true"], [role="textbox"]',
        ) !== null
    );
}

function looksLikeBeneficiaryRows(text: string): boolean {
    const header = text.trim().split(/\r?\n/, 1)[0]?.toLowerCase() ?? '';

    return (
        /[,;\t]/.test(header) &&
        /\b(amount|value)\b/.test(header) &&
        /\b(name|mobile|phone|bank|account|email)\b/.test(header) &&
        text.trim().includes('\n')
    );
}

function pasteIntakeFromPage(event: ClipboardEvent): void {
    if (
        intakeForm.processing ||
        event.defaultPrevented ||
        isEditablePasteTarget(event.target)
    ) {
        return;
    }

    const text = event.clipboardData?.getData('text/plain') ?? '';

    if (!looksLikeBeneficiaryRows(text)) {
        return;
    }

    event.preventDefault();
    submitPastedIntake(text);
}

function dropIntake(event: DragEvent): void {
    intakeDragDepth.value = 0;
    isDraggingIntake.value = false;

    if (intakeForm.processing) {
        return;
    }

    const files = Array.from(event.dataTransfer?.files ?? []);

    if (files.length > 1) {
        intakeFileError.value = 'Choose one recipient file at a time.';

        return;
    }

    if (files.length === 1) {
        submitIntakeFile(files[0]);

        return;
    }

    submitPastedIntake(event.dataTransfer?.getData('text/plain') ?? '');
}

onMounted(() => window.addEventListener('paste', pasteIntakeFromPage));
onBeforeUnmount(() => window.removeEventListener('paste', pasteIntakeFromPage));

function createWorksheet(): void {
    form.post(store().url, {
        preserveScroll: true,
        onSuccess: () => form.reset('name', 'event_reference'),
    });
}

function createEndpointCampaign(): void {
    if (!props.endpoint_campaign_form?.action_url) {
        return;
    }

    endpointForm.transform((data) => ({
        ...data,
        claim_delivery: Number(data.collection_amount) > 0 ? data.claim_delivery : null,
        settlement_pay_code: Number(data.collection_amount) > 0 ? data.settlement_pay_code : null,
        settlement_destination: Number(data.collection_amount) > 0 && data.settlement_pay_code ? data.settlement_destination : null,
    })).post(props.endpoint_campaign_form.action_url, {
        preserveScroll: true,
        onSuccess: () => {
            endpointForm.reset(
                'title',
                'description',
                'endpoint_slug',
                'collection_amount',
                'claim_delivery',
                'settlement_pay_code',
                'settlement_destination',
                'qr_merchant_name',
                'shirt_colors',
                'shirt_sizes',
                'shirt_default_color',
                'shirt_default_size',
                'starts_limit',
                'budget_cap_minor',
                'starts_at',
                'expires_at',
                'daily_window_start',
                'daily_window_end',
            );
        },
    });
}

const paymentAssignment = useForm({ participant_name: '' });

function assignCollectionPayment(event: SubmitEvent, url: string): void {
    if (paymentAssignment.processing || !(event.currentTarget instanceof HTMLFormElement)) {
        return;
    }

    paymentAssignment.participant_name = String(new FormData(event.currentTarget).get('participant_name') ?? '').trim();
    paymentAssignment.patch(url, { preserveScroll: true });
}

function deleteWorksheet(worksheet: CampaignWorksheet): void {
    if (
        !window.confirm(
            `Delete “${worksheet.name}”? Its draft beneficiaries and staged imports will be permanently removed.`,
        )
    ) {
        return;
    }

    deleteForm.delete(destroy(worksheet.reference).url, {
        preserveScroll: true,
    });
}

function authorizeWorksheet(worksheet: CampaignWorksheet): void {
    if (
        worksheet.status !== 'draft' ||
        worksheet.beneficiary_count === 0 ||
        authorizationForm.processing
    ) {
        return;
    }

    authorizingWorksheet.value = worksheet.reference;
    authorizationForm.post(authorizations.store(worksheet.reference).url, {
        preserveScroll: true,
        onFinish: () => {
            authorizingWorksheet.value = null;
        },
    });
}

function pauseEndpointCampaign(campaign: EndpointCampaign): void {
    if (!campaign.actions?.pause_url || endpointStatusForm.processing) {
        return;
    }

    endpointStatusForm.patch(campaign.actions.pause_url, {
        preserveScroll: true,
    });
}

function resumeEndpointCampaign(campaign: EndpointCampaign): void {
    if (!campaign.actions?.resume_url || endpointStatusForm.processing) {
        return;
    }

    endpointStatusForm.patch(campaign.actions.resume_url, {
        preserveScroll: true,
    });
}

function selectedEndpointTemplateId(campaign: EndpointCampaign): number | null {
    return (
        endpointTemplateSelections.value[campaign.reference] ??
        campaign.template?.id ??
        null
    );
}

function endpointTemplateChanged(campaign: EndpointCampaign): boolean {
    const selected = selectedEndpointTemplateId(campaign);

    return selected !== null && selected !== (campaign.template?.id ?? null);
}

function selectEndpointTemplate(
    campaign: EndpointCampaign,
    event: Event,
): void {
    const target = event.target as HTMLSelectElement | null;

    endpointTemplateSelections.value[campaign.reference] = target?.value
        ? Number(target.value)
        : null;
}

function updateEndpointTemplate(campaign: EndpointCampaign): void {
    const templateId = selectedEndpointTemplateId(campaign);
    const template = payCodeTemplates.value.find(
        (candidate) => candidate.id === templateId,
    );

    if (
        !campaign.actions?.template_update_url ||
        endpointTemplateForm.processing ||
        templateId === null ||
        template === undefined ||
        !endpointTemplateChanged(campaign)
    ) {
        return;
    }

    if (
        !window.confirm(
            `Update “${campaign.title}” to use “${template.name}” for future starts?\n\nThe public link and QR stay the same. People who already started keep their original Pay Code.`,
        )
    ) {
        return;
    }

    endpointTemplateForm.pay_code_template_id = templateId;
    endpointTemplateForm.patch(campaign.actions.template_update_url, {
        preserveScroll: true,
        onSuccess: () => {
            endpointTemplateSelections.value[campaign.reference] = templateId;
        },
    });
}

function display(value: string): string {
    return value
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function peso(minor: number): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(minor / 100);
}

function selectedTemplate(): CampaignPayCodeTemplate | undefined {
    return payCodeTemplates.value.find(
        (template) => template.id === endpointForm.pay_code_template_id,
    );
}

function selectedUsageProfile(): CampaignUsageProfile | undefined {
    return usageProfiles.value.find(
        (profile) => profile.key === endpointForm.usage_key,
    );
}

function templateSummary(template: CampaignPayCodeTemplate | null): string {
    if (template === null) {
        return 'Template unavailable';
    }

    const inputs =
        template.input_fields.length > 0
            ? `${template.input_fields.length} field${template.input_fields.length === 1 ? '' : 's'}`
            : 'standard claim';

    return `${display(template.flow_type)} · ${peso(template.amount_minor)} · ${inputs}`;
}

function campaignExposure(campaign: EndpointCampaign): string {
    if (campaign.entry_mode === 'reusable_payment_qr') {
        const qr = campaign.payment_qr;
        if (!qr) return 'Payment QR Ph not created';
        return qr.amount_mode === 'fixed' && qr.fixed_amount_minor !== null
            ? `${campaignMoney(qr.fixed_amount_minor, qr.currency)} per payment`
            : 'Payer enters amount';
    }
    const amount = campaign.template?.amount_minor ?? 0;
    const maxStarts = campaign.starts_limit ?? null;

    if (amount <= 0 || maxStarts === null) {
        return amount > 0 ? `${peso(amount)} each` : 'No principal';
    }

    return `${peso(amount * maxStarts)} cap`;
}

function campaignMoney(minor: number, currency: string): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency,
    }).format(minor / 100);
}

function campaignEndpointPath(campaign: EndpointCampaign): string {
    try {
        return new URL(campaign.public_url).pathname;
    } catch {
        return `/x/o/${campaign.merchant_slug}/${campaign.endpoint_slug}`;
    }
}

function campaignProgress(campaign: EndpointCampaign): string {
    const progress = campaign.progress ?? {
        started: campaign.usage_count,
        completed: 0,
        in_progress: campaign.usage_count,
        source: 'starts',
    };

    return `${progress.started} started · ${progress.completed} completed · ${progress.in_progress} in progress`;
}

function campaignCreatedLine(campaign: EndpointCampaign): string {
    const created = updatedRelativeTime(campaign.created_at);
    const creator = campaign.creator?.name ?? 'Account owner';

    return `Created ${created} by ${creator}`;
}

function availabilityClasses(key: string): string {
    if (key === 'open') {
        return 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300';
    }

    if (key === 'scheduled' || key === 'outside_hours') {
        return 'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300';
    }

    if (key === 'paused') {
        return 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300';
    }

    return 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300';
}

function endpointAvailabilitySummary(campaign: EndpointCampaign): string {
    const parts = [
        campaign.starts_limit
            ? `${campaign.usage_count} of ${campaign.starts_limit} starts used`
            : `${campaign.usage_count} starts`,
        campaign.expires_at
            ? `Expires ${updatedRelativeTime(campaign.expires_at)}`
            : 'Open until paused',
    ];

    return parts.join(' · ');
}

function openEndpointStamp(campaign: EndpointCampaign): void {
    endpointReturnFocus =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    selectedEndpointStamp.value = campaign;
    nextTick(() => endpointDialog.value?.focus());
}

function provisionPaymentQr(campaign: EndpointCampaign): void {
    const url = campaign.actions?.payment_qr_provision_url;
    if (!url) return;

    endpointPaymentQrForm.post(url, { preserveScroll: true });
}

function openPaymentQrStamp(campaign: EndpointCampaign): void {
    selectedPaymentQrStamp.value = campaign;
}

function closePaymentQrStamp(): void {
    selectedPaymentQrStamp.value = null;
}

function paymentMonitoringLabel(campaign: EndpointCampaign): string {
    const status = campaign.payment_monitoring?.status;

    if (status === 'live') return 'Live';
    if (status === 'needs_attention') return 'Needs attention';
    if (status === 'unavailable') return 'Unavailable';

    return 'Paused';
}

function paymentMonitoringClasses(campaign: EndpointCampaign): string {
    const status = campaign.payment_monitoring?.status;

    if (status === 'live') {
        return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200';
    }

    if (status === 'needs_attention') {
        return 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200';
    }

    return 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200';
}

function canStartPaymentMonitoring(campaign: EndpointCampaign): boolean {
    const monitoring = campaign.payment_monitoring;

    return (
        monitoring?.control_mode === 'paused' &&
        monitoring.schedule_enabled &&
        monitoring.runtime_mode === 'scheduled' &&
        monitoring.eligibility_reason === null
    );
}

function openPaymentMonitoring(campaign: EndpointCampaign): void {
    selectedMonitoringCampaign.value = campaign;
    paymentMonitoringForm.clearErrors();
    paymentMonitoringForm.mode =
        campaign.payment_monitoring?.control_mode === 'live'
            ? 'paused'
            : 'live';
    paymentMonitoringForm.expected_generation =
        campaign.payment_monitoring?.generation ?? 0;
    paymentMonitoringForm.reason = '';
}

function closePaymentMonitoring(): void {
    selectedMonitoringCampaign.value = null;
    paymentMonitoringForm.clearErrors();
}

function updatePaymentMonitoring(): void {
    const campaign = selectedMonitoringCampaign.value;
    const url = campaign?.actions?.payment_monitoring_url;

    if (!campaign || !url || paymentMonitoringForm.processing) return;

    paymentMonitoringForm.patch(url, {
        preserveScroll: true,
        onSuccess: closePaymentMonitoring,
    });
}

function closeEndpointStamp(): void {
    selectedEndpointStamp.value = null;
    nextTick(() => endpointReturnFocus?.focus());
}

function trapEndpointFocus(event: KeyboardEvent): void {
    const items = endpointDialog.value?.querySelectorAll<HTMLElement>(
        'button:not(:disabled), a[href]',
    );
    if (!items?.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (
        event.shiftKey &&
        (document.activeElement === first ||
            document.activeElement === endpointDialog.value)
    ) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
}

async function copyEndpointUrl(url: string): Promise<void> {
    const clipboard = globalThis.navigator?.clipboard;

    if (!clipboard?.writeText) {
        return;
    }

    await clipboard.writeText(url);
}

const claimLinkStatus = ref<{ url: string; message: string; showUrl?: boolean } | null>(null);

async function copyClaimLink(url: string): Promise<void> {
    try {
        if (!navigator.clipboard?.writeText) {
            throw new Error('Clipboard unavailable');
        }

        await copyEndpointUrl(url);
        claimLinkStatus.value = { url, message: 'Claim link copied.' };
    } catch {
        claimLinkStatus.value = { url, message: 'Copy the link below and share it privately.', showUrl: true };
    }
}

async function shareClaimLink(url: string): Promise<void> {
    if (!navigator.share) {
        await copyClaimLink(url);
        return;
    }

    try {
        await navigator.share({ title: 'Complete your payment details', url });
    } catch (error) {
        if (!(error instanceof Error) || error.name !== 'AbortError') {
            await copyClaimLink(url);
        }
    }
}

function activityLabel(): string {
    if (visibleWorksheets.value.length === 0) {
        return 'No batches';
    }

    const authorized = visibleWorksheets.value.filter(
        (worksheet) => worksheet.status === 'authorized',
    ).length;

    if (authorized > 0) {
        return authorized === visibleWorksheets.value.length
            ? 'Authorized'
            : `${authorized} authorized`;
    }

    return 'Draft only';
}

function statusClasses(status: string): string {
    if (status === 'authorized' || status === 'completed') {
        return 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300';
    }

    if (status === 'awaiting_officer' || status === 'awaiting_authorization') {
        return 'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300';
    }

    return 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300';
}

function batchActionLabel(worksheet: CampaignWorksheet): string {
    if (worksheet.status === 'draft') {
        return worksheet.beneficiary_count > 0
            ? 'Authorize Batch'
            : 'Continue';
    }

    if (
        worksheet.status === 'awaiting_officer' ||
        worksheet.status === 'awaiting_authorization'
    ) {
        return 'View Approval';
    }

    if (worksheet.status === 'authorized') {
        return 'Open Batch';
    }

    return 'View Results';
}

const updatedRelativeTime = (value: string | null): string =>
    formatRelativeTime(value, Date.now()) ?? 'Time unavailable';
</script>

<template>
    <CockpitLayout
        active-navigation="campaigns"
        mobile-presentation="edge"
        :cockpit-header-read-model="props.cockpit_header_read_model"
    >
        <main
            class="mx-auto max-w-7xl space-y-5 px-4 md:px-0"
            data-testid="cockpit-campaigns-page"
        >
            <section
                class="-mx-4 border-y border-slate-200 bg-white p-4 shadow-none md:mx-0 md:rounded-2xl md:border md:shadow-sm dark:border-slate-800 dark:bg-slate-900"
                data-testid="cockpit-campaigns-orientation"
            >
                <div
                    class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between"
                >
                    <div>
                        <div
                            class="flex items-center gap-2 text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                        >
                            <ClipboardList
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            {{ activeCopy.eyebrow }}
                        </div>
                        <h1
                            class="mt-1 text-xl font-semibold text-slate-950 dark:text-slate-50"
                        >
                            {{ activeCopy.title }}
                        </h1>
                        <p
                            class="mt-1 max-w-2xl text-sm leading-5 text-slate-600 dark:text-slate-300"
                        >
                            {{ activeCopy.description }}
                        </p>
                    </div>
                    <dl class="grid grid-cols-2 gap-2 text-xs sm:w-72">
                        <div
                            class="rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-950"
                        >
                            <dt class="text-slate-500 dark:text-slate-400">
                                {{
                                    activeFlavor === 'payroll'
                                        ? 'Runs'
                                        : 'Batches'
                                }}
                            </dt>
                            <dd
                                class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                            >
                                {{ visibleWorksheets.length }}
                            </dd>
                        </div>
                        <div
                            class="rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-950"
                        >
                            <dt class="text-slate-500 dark:text-slate-400">
                                {{ activeCopy.people }}
                            </dt>
                            <dd
                                class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                            >
                                {{ visiblePeopleCount }}
                            </dd>
                        </div>
                    </dl>
                </div>
                <div
                    class="mt-4 grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1 sm:grid-cols-4 dark:bg-slate-950"
                    role="group"
                    aria-label="Campaign flavor"
                    data-testid="campaign-flavor-switch"
                >
                    <button
                        v-for="flavor in campaignFlavors"
                        :key="flavor"
                        type="button"
                        :aria-pressed="activeFlavor === flavor"
                        :data-testid="`campaign-flavor-${flavor === 'assistance' ? 'ayuda' : flavor}`"
                        :class="
                            activeFlavor === flavor
                                ? 'bg-white text-slate-950 shadow-sm dark:bg-slate-800 dark:text-white'
                                : 'text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'
                        "
                        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-3 text-sm font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500"
                        @click="activeFlavor = flavor"
                    >
                        <BriefcaseBusiness
                            v-if="flavor === 'payroll'"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <HandCoins
                            v-else-if="flavor === 'assistance'"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <PlayCircle
                            v-else-if="flavor === 'gaming'"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <QrCode v-else class="size-4" aria-hidden="true" />
                        {{
                            flavor === 'payroll'
                                ? 'Payroll'
                                : flavor === 'assistance'
                                  ? 'Ayuda'
                                  : flavor === 'gaming'
                                    ? 'Gaming'
                                    : 'Endpoints'
                        }}
                    </button>
                </div>
            </section>

            <section
                v-if="activeFlavor !== 'endpoints'"
                class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]"
            >
                <div
                    class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
                >
                    <div
                        class="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-800"
                    >
                        <div>
                            <p
                                class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                            >
                                Your Batches
                            </p>
                            <h2
                                class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                            >
                                {{ activeCopy.listTitle }}
                            </h2>
                        </div>
                        <span
                            class="rounded-full bg-slate-100 px-2 py-1 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200"
                            >{{ activityLabel() }}</span
                        >
                    </div>

                    <div
                        v-if="visibleWorksheets.length === 0"
                        class="flex min-h-64 flex-col items-center justify-center px-6 text-center"
                    >
                        <Users
                            class="size-8 text-slate-300 dark:text-slate-700"
                            aria-hidden="true"
                        />
                        <p
                            class="mt-3 font-semibold text-slate-950 dark:text-slate-50"
                        >
                            {{ activeCopy.emptyTitle }}
                        </p>
                        <p
                            class="mt-1 max-w-sm text-sm leading-5 text-slate-500 dark:text-slate-400"
                        >
                            {{ activeCopy.emptyDescription }}
                        </p>
                    </div>

                    <div
                        v-else
                        class="divide-y divide-slate-200 dark:divide-slate-800"
                    >
                        <article
                            v-for="worksheet in visibleWorksheets"
                            :key="worksheet.reference"
                            class="@container @3xl:grid-cols-[minmax(0,1fr)_auto] @3xl:items-center grid gap-3 px-4 py-3"
                            :title="worksheet.reference"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <a
                                        :href="show(worksheet.reference).url"
                                        class="truncate font-semibold text-slate-950 hover:underline dark:text-slate-50"
                                        >{{ worksheet.name }}</a
                                    >
                                    <span
                                        class="rounded-full bg-slate-100 px-2 py-0.5 text-[0.65rem] font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                        >{{ display(worksheet.profile) }}</span
                                    >
                                    <span
                                        :class="statusClasses(worksheet.status)"
                                        class="rounded-full px-2 py-0.5 text-[0.65rem] font-semibold"
                                        >{{ display(worksheet.status) }}</span
                                    >
                                </div>
                                <p
                                    class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                >
                                    {{ display(worksheet.fulfillment_mode) }} ·
                                    updated
                                    <time
                                        :datetime="
                                            worksheet.updated_at ?? undefined
                                        "
                                        :title="
                                            formatAbsoluteTime(
                                                worksheet.updated_at,
                                            )
                                        "
                                        >{{
                                            updatedRelativeTime(
                                                worksheet.updated_at,
                                            )
                                        }}</time
                                    >
                                </p>
                            </div>
                            <div
                                class="@xl:flex-row @xl:items-center @xl:justify-end flex flex-col gap-3"
                            >
                                <dl
                                    class="@xl:w-auto @xl:min-w-44 @xl:text-right grid w-full grid-cols-2 gap-x-5 text-left text-xs"
                                >
                                    <div>
                                        <dt
                                            class="text-slate-500 dark:text-slate-400"
                                        >
                                            {{ activeCopy.people }}
                                        </dt>
                                        <dd
                                            class="font-semibold text-slate-950 dark:text-slate-50"
                                        >
                                            {{ worksheet.beneficiary_count }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt
                                            class="text-slate-500 dark:text-slate-400"
                                        >
                                            {{ activeCopy.total }}
                                        </dt>
                                        <dd
                                            class="font-semibold text-slate-950 dark:text-slate-50"
                                        >
                                            {{
                                                peso(worksheet.principal_minor)
                                            }}
                                        </dd>
                                    </div>
                                </dl>
                                <div
                                    class="@xl:w-auto flex w-full items-center gap-2"
                                >
                                    <button
                                        v-if="
                                            worksheet.status === 'draft' &&
                                            worksheet.beneficiary_count > 0
                                        "
                                        type="button"
                                        :data-testid="`campaign-activity-create-approval-${worksheet.reference}`"
                                        :disabled="authorizationForm.processing"
                                        title="Freeze this recipient list and authorize its payouts."
                                        class="@xl:flex-none inline-flex min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg bg-slate-950 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-slate-100 dark:text-slate-950 dark:hover:bg-white"
                                        @click="
                                            authorizeWorksheet(worksheet)
                                        "
                                    >
                                        <LockKeyhole
                                            class="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {{
                                            authorizingWorksheet ===
                                            worksheet.reference
                                                ? 'Creating…'
                                                : batchActionLabel(worksheet)
                                        }}
                                    </button>
                                    <a
                                        v-else
                                        :href="show(worksheet.reference).url"
                                        class="@xl:flex-none inline-flex min-w-0 flex-1 items-center justify-center rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 transition hover:border-slate-400 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
                                    >
                                        {{ batchActionLabel(worksheet) }}
                                    </a>
                                    <button
                                        v-if="worksheet.status === 'draft'"
                                        type="button"
                                        :aria-label="`Delete draft ${worksheet.name}`"
                                        :disabled="deleteForm.processing"
                                        class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-rose-200 text-rose-600 transition hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-rose-900 dark:text-rose-300 dark:hover:bg-rose-950/40"
                                        @click="deleteWorksheet(worksheet)"
                                    >
                                        <Trash2
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </div>
                            </div>
                        </article>
                    </div>
                </div>

                <div class="space-y-3">
                    <section
                        class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900"
                    >
                        <div class="flex items-center gap-2">
                            <FileSpreadsheet
                                class="size-4 text-slate-500 dark:text-slate-400"
                                aria-hidden="true"
                            />
                            <div>
                                <p
                                    class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                                >
                                    New Batch
                                </p>
                                <h2
                                    class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                                >
                                    {{ activeCopy.importTitle }}
                                </h2>
                            </div>
                        </div>
                        <p
                            class="mt-2 text-sm leading-5 text-slate-600 dark:text-slate-300"
                        >
                            {{ activeCopy.importDescription }}
                        </p>
                        <div
                            data-testid="campaign-import-drop-zone"
                            role="group"
                            :tabindex="intakeForm.processing ? -1 : 0"
                            :aria-disabled="intakeForm.processing"
                            :aria-label="`Add ${activeCopy.person} list from CSV, Excel, or pasted rows`"
                            class="mt-3 flex min-h-32 cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed px-5 py-5 text-center transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500"
                            :class="
                                isDraggingIntake
                                    ? 'border-sky-500 bg-sky-50 ring-4 ring-sky-100 dark:border-sky-400 dark:bg-sky-950/40 dark:ring-sky-950'
                                    : 'border-slate-300 bg-slate-50/70 hover:border-sky-400 hover:bg-sky-50/60 dark:border-slate-700 dark:bg-slate-950/60 dark:hover:border-sky-500 dark:hover:bg-sky-950/30'
                            "
                            @click="focusIntakeDropZone"
                            @keydown.enter.prevent="openIntakeFilePicker"
                            @keydown.space.prevent="openIntakeFilePicker"
                            @dragenter.prevent="beginIntakeDrag"
                            @dragover.prevent
                            @dragleave.prevent="endIntakeDrag"
                            @drop.prevent="dropIntake"
                            @paste.stop.prevent="pasteIntake"
                        >
                            <span
                                class="inline-flex size-10 items-center justify-center rounded-full bg-white text-sky-600 shadow-sm dark:bg-slate-900 dark:text-sky-300"
                            >
                                <Upload class="size-5" aria-hidden="true" />
                            </span>
                            <p
                                class="mt-3 text-sm font-semibold text-slate-950 dark:text-slate-50"
                            >
                                {{
                                    intakeForm.processing
                                        ? `Reading ${activeCopy.people}…`
                                        : isDraggingIntake
                                          ? 'Drop To Inspect'
                                          : 'Choose A File Or Paste Rows'
                                }}
                            </p>
                            <button
                                v-if="!intakeForm.processing"
                                type="button"
                                class="mt-3 inline-flex items-center gap-1.5 rounded-lg bg-slate-950 px-3 py-2 text-xs font-semibold text-white transition hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500 dark:bg-slate-100 dark:text-slate-950 dark:hover:bg-white"
                                @click.stop="openIntakeFilePicker"
                            >
                                <Upload class="size-3.5" aria-hidden="true" />
                                Choose File
                            </button>
                            <p
                                class="mt-3 text-[0.65rem] font-semibold uppercase tracking-[0.14em] text-slate-400 dark:text-slate-500"
                            >
                                CSV · XLSX · Copied Rows
                            </p>
                        </div>
                        <input
                            ref="intakeFileInput"
                            type="file"
                            accept=".csv,.xlsx"
                            class="sr-only"
                            :disabled="intakeForm.processing"
                            tabindex="-1"
                            aria-hidden="true"
                            @change="uploadIntake"
                        />
                        <p
                            v-if="intakeFileError || intakeForm.errors.file"
                            class="mt-2 text-xs text-rose-600 dark:text-rose-300"
                        >
                            {{ intakeFileError || intakeForm.errors.file }}
                        </p>
                    </section>

                    <details
                        class="rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
                    >
                        <summary class="cursor-pointer list-none p-4">
                            <div class="flex items-center gap-2">
                                <Plus
                                    class="size-4 text-slate-500 dark:text-slate-400"
                                    aria-hidden="true"
                                />
                                <div>
                                    <p
                                        class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                                    >
                                        Start Empty
                                    </p>
                                    <h2
                                        class="mt-0.5 text-sm font-semibold text-slate-950 dark:text-slate-50"
                                    >
                                        {{ activeCopy.emptyBatchTitle }}
                                    </h2>
                                </div>
                            </div>
                        </summary>
                        <form
                            class="border-t border-slate-200 p-4 dark:border-slate-800"
                            @submit.prevent="createWorksheet"
                        >
                            <div class="flex items-center gap-2">
                                <Plus
                                    class="size-4 text-slate-500 dark:text-slate-400"
                                    aria-hidden="true"
                                />
                                <div>
                                    <p
                                        class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                                    >
                                        New Batch
                                    </p>
                                    <h2
                                        class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                                    >
                                        {{
                                            activeFlavor === 'payroll'
                                                ? 'Payroll Details'
                                                : 'Distribution Details'
                                        }}
                                    </h2>
                                </div>
                            </div>

                            <div class="mt-4 space-y-3">
                                <label
                                    class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                                >
                                    {{
                                        activeFlavor === 'payroll'
                                            ? 'Payroll Name'
                                            : 'Distribution Name'
                                    }}
                                    <input
                                        v-model="form.name"
                                        type="text"
                                        maxlength="160"
                                        :placeholder="
                                            activeCopy.namePlaceholder
                                        "
                                        class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                    />
                                    <span
                                        v-if="form.errors.name"
                                        class="text-xs font-normal text-rose-600 dark:text-rose-300"
                                        >{{ form.errors.name }}</span
                                    >
                                </label>

                                <label
                                    v-if="activeFlavor === 'gaming'"
                                    class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                                >
                                    Game or event reference
                                    <input
                                        v-model="form.event_reference"
                                        type="text"
                                        maxlength="191"
                                        required
                                        placeholder="EVENT-2026-001"
                                        class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50"
                                    />
                                    <span v-if="form.errors.event_reference" class="text-xs text-rose-600 dark:text-rose-300">{{ form.errors.event_reference }}</span>
                                </label>

                                <label
                                    class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                                >
                                    Payment Method
                                    <select
                                        v-model="form.fulfillment_mode"
                                        class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                    >
                                        <option value="pay_code_distribution">
                                            Pay Code distribution
                                        </option>
                                        <option value="direct_bank_transfer">
                                            Direct bank transfer
                                        </option>
                                    </select>
                                </label>
                            </div>

                            <button
                                type="submit"
                                :disabled="form.processing"
                                class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-950 px-3 py-2.5 text-sm font-semibold text-white transition hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-slate-100 dark:text-slate-950 dark:hover:bg-white"
                            >
                                <Send class="size-4" aria-hidden="true" />
                                {{
                                    form.processing
                                        ? 'Creating…'
                                        : activeFlavor === 'payroll'
                                          ? 'Create Payroll Run'
                                          : 'Create Distribution Batch'
                                }}
                            </button>
                            <p
                                class="mt-2 text-center text-xs leading-4 text-slate-500 dark:text-slate-400"
                            >
                                Begins as a draft.
                            </p>
                        </form>
                    </details>
                </div>
            </section>

            <section
                v-else
                class="grid min-w-0 gap-5"
                data-testid="campaign-endpoint-canvas"
            >
                <CockpitCampaignWorkflowDraftEditor
                    v-if="workflow_drafts"
                    :catalog="workflow_drafts"
                    :templates="pay_code_templates ?? []"
                />
                <div
                    class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
                >
                    <div
                        class="flex flex-col gap-3 border-b border-slate-200 px-4 py-3 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800"
                    >
                        <div>
                            <p
                                class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                            >
                                Public Campaign Links
                            </p>
                            <h2
                                class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                            >
                                Endpoint Campaigns
                            </h2>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <Link
                                v-if="
                                    props.commercial_pay_code_scenario_runner_enabled
                                "
                                :href="
                                    showCommercialPayCodeScenarioRunner.url()
                                "
                                class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 transition hover:border-violet-300 hover:text-violet-700 dark:border-slate-700 dark:text-slate-200 dark:hover:border-violet-700 dark:hover:text-violet-300"
                                data-testid="commercial-pay-code-scenario-runner-link"
                            >
                                <HandCoins
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Test commercial issuance
                            </Link>
                            <Link
                                :href="showPolicyLifecycle()"
                                class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 transition hover:border-indigo-300 hover:text-indigo-700 dark:border-slate-700 dark:text-slate-200 dark:hover:border-indigo-700 dark:hover:text-indigo-300"
                                data-testid="campaign-policy-lifecycle-link"
                            >
                                <HeartPulse
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Policy lifecycle
                            </Link>
                            <Link
                                :href="showScenarioRunner.url()"
                                class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 transition hover:border-emerald-300 hover:text-emerald-700 dark:border-slate-700 dark:text-slate-200 dark:hover:border-emerald-700 dark:hover:text-emerald-300"
                                data-testid="campaign-endpoint-scenario-runner-link"
                            >
                                <PlayCircle
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                Test endpoint lifecycle
                            </Link>
                            <span
                                class="w-fit rounded-full bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300"
                                >{{ endpointCampaigns.length }}
                                {{
                                    endpointCampaigns.length === 1
                                        ? 'campaign'
                                        : 'campaigns'
                                }}</span
                            >
                        </div>
                    </div>

                    <div
                        v-if="endpointCampaigns.length === 0"
                        class="flex min-h-72 flex-col items-center justify-center px-6 text-center"
                    >
                        <QrCode
                            class="size-9 text-slate-300 dark:text-slate-700"
                            aria-hidden="true"
                        />
                        <p
                            class="mt-3 font-semibold text-slate-950 dark:text-slate-50"
                        >
                            No endpoint campaigns yet
                        </p>
                        <p
                            class="mt-1 max-w-sm text-sm leading-5 text-slate-500 dark:text-slate-400"
                        >
                            Create one from a saved Pay Code template. The
                            public link mints a fresh Pay Code when opened.
                        </p>
                    </div>

                    <div
                        v-else
                        data-testid="campaign-endpoint-list"
                        role="list"
                        aria-label="Endpoint campaigns"
                        class="divide-y divide-slate-200 dark:divide-slate-800"
                    >
                        <div
                            aria-hidden="true"
                            class="hidden gap-4 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-500 xl:grid xl:grid-cols-[minmax(0,2.2fr)_8rem_minmax(0,1.5fr)_minmax(0,1.4fr)_13rem] dark:bg-slate-950 dark:text-slate-400"
                        >
                            <span>Endpoint</span><span>Availability</span
                            ><span>Activity</span><span>Amount / exposure</span
                            ><span>Actions</span>
                        </div>
                        <article
                            v-for="campaign in endpointCampaigns"
                            :key="campaign.reference"
                            role="listitem"
                            class="grid min-w-0 gap-3 p-4 xl:grid-cols-[minmax(0,2.2fr)_8rem_minmax(0,1.5fr)_minmax(0,1.4fr)_13rem] xl:items-center xl:gap-4"
                            :data-testid="`campaign-endpoint-card-${campaign.reference}`"
                        >
                            <div class="min-w-0">
                                <h3
                                    class="break-words text-sm font-semibold text-slate-950 dark:text-slate-50"
                                >
                                    {{ campaign.title }}
                                </h3>
                                <p
                                    class="mt-1 break-all text-xs font-medium text-slate-700 dark:text-slate-200"
                                    data-testid="campaign-endpoint-identifier"
                                    :title="campaign.public_url"
                                >
                                    {{ campaignEndpointPath(campaign) }}
                                </p>
                                <p
                                    class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                >
                                    {{ campaignCreatedLine(campaign) }}
                                </p>
                            </div>
                            <div>
                                <span
                                    :class="
                                        availabilityClasses(
                                            campaign.availability_state?.key ??
                                                campaign.status,
                                        )
                                    "
                                    class="inline-flex rounded-full px-2 py-1 text-xs font-semibold"
                                    >{{
                                        campaign.availability_state?.label ??
                                        display(campaign.status)
                                    }}</span
                                >
                            </div>
                            <div class="min-w-0">
                                <div
                                    v-if="
                                        campaign.entry_mode ===
                                        'reusable_payment_qr'
                                    "
                                    data-testid="campaign-payment-progress"
                                    class="space-y-1 text-sm"
                                >
                                    <details v-if="campaign.collection_payments" class="space-y-2">
                                        <summary class="cursor-pointer font-semibold">
                                            {{ campaign.collection_payments.length }} confirmed payments
                                        </summary>
                                        <p v-if="!campaign.collection_payments.length">No payments yet.</p>
                                        <form
                                            v-for="payment in campaign.collection_payments"
                                            :key="payment.reference"
                                            class="flex flex-wrap items-end gap-2"
                                            @submit.prevent="assignCollectionPayment($event, payment.assign_url)"
                                        >
                                            <span>Paid · {{ campaignMoney(payment.amount_minor, 'PHP') }} · {{ updatedRelativeTime(payment.recognized_at) }} · {{ payment.reference }}</span>
                                            <Link v-if="payment.pay_code_url" :href="payment.pay_code_url">
                                                {{ payment.pay_code }} · {{ payment.claimed ? 'Claimed' : payment.shirt_claim ? 'Shirt details pending' : 'Name pending' }}
                                            </Link>
                                            <span v-if="payment.pay_code && payment.claim_delivery !== 'share_only'">
                                                SMS {{ payment.sms_status ? display(payment.sms_status).toLowerCase() : 'not sent' }}
                                            </span>
                                            <span v-if="payment.claim_link_pending">Claim link pending</span>
                                            <div v-if="payment.claim_url && !payment.claimed" class="flex flex-wrap items-center gap-2">
                                                <button type="button" class="rounded-lg border px-2 py-1" @click="shareClaimLink(payment.claim_url)">Share claim link</button>
                                                <button type="button" class="rounded-lg border px-2 py-1" @click="copyClaimLink(payment.claim_url)">Copy link</button>
                                                <template v-if="claimLinkStatus?.url === payment.claim_url">
                                                    <span role="status">{{ claimLinkStatus.message }}</span>
                                                    <input v-if="claimLinkStatus.showUrl" :value="payment.claim_url" aria-label="Private claim link" readonly @focus="($event.target as HTMLInputElement).select()" />
                                                </template>
                                            </div>
                                            <dl v-if="payment.shirt_claim && payment.shirt_answers" class="flex flex-wrap gap-3">
                                                <div><dt>Name</dt><dd>{{ payment.participant_name }}</dd></div>
                                                <div><dt>Color</dt><dd>{{ payment.shirt_answers.color }}</dd></div>
                                                <div><dt>Size</dt><dd>{{ payment.shirt_answers.size }}</dd></div>
                                                <div v-if="payment.shirt_answers.remarks">
                                                    <dt>Remarks</dt><dd>{{ payment.shirt_answers.remarks }}</dd>
                                                </div>
                                            </dl>
                                            <label v-if="!payment.shirt_claim" class="grid gap-1">
                                                Name
                                                <input
                                                    name="participant_name"
                                                    :value="payment.participant_name ?? ''"
                                                    required
                                                    maxlength="120"
                                                    class="rounded-lg border px-2 py-1"
                                                />
                                            </label>
                                            <button v-if="!payment.shirt_claim" type="submit" :disabled="paymentAssignment.processing" class="rounded-lg border px-2 py-1">
                                                Save name
                                            </button>
                                        </form>
                                        <p v-if="paymentAssignment.errors.participant_name" role="alert">
                                            {{ paymentAssignment.errors.participant_name }}
                                        </p>
                                    </details>
                                    <template v-else-if="campaign.payment_progress">
                                        <p
                                            class="font-semibold text-slate-950 dark:text-slate-50"
                                        >
                                            {{
                                                campaign.payment_progress
                                                    .paid_leads
                                            }}
                                            {{ campaign.payment_progress.paid_leads === 1 ? 'paid lead' : 'paid leads' }}
                                        </p>
                                        <p
                                            v-for="amount in campaign
                                                .payment_progress
                                                .received_amounts"
                                            :key="amount.currency"
                                        >
                                            {{
                                                campaignMoney(
                                                    amount.amount_minor,
                                                    amount.currency,
                                                )
                                            }}
                                            received
                                        </p>
                                        <p>
                                            {{
                                                campaign.payment_progress
                                                    .details_submitted
                                            }}
                                            details submitted ·
                                            {{
                                                campaign.payment_progress
                                                    .demo_summaries_ready
                                            }}
                                            {{
                                                campaign.payment_progress
                                                    .summary_label
                                            }}
                                        </p>
                                        <p>
                                            {{
                                                campaign.payment_progress
                                                    .awaiting_claim
                                            }}
                                            awaiting claim
                                        </p>
                                        <p
                                            v-if="
                                                campaign.payment_progress
                                                    .awaiting_invitation
                                            "
                                        >
                                            {{
                                                campaign.payment_progress
                                                    .awaiting_invitation
                                            }}
                                            awaiting invitation
                                        </p>
                                    </template>
                                    <p v-else>Payment activity unavailable</p>
                                </div>
                                <p
                                    v-else
                                    class="text-sm font-semibold text-slate-950 dark:text-slate-50"
                                    data-testid="campaign-endpoint-progress"
                                >
                                    {{ campaignProgress(campaign) }}
                                </p>
                                <p
                                    v-if="campaign.payment_attention"
                                    class="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200"
                                    data-testid="campaign-payment-evidence-attention"
                                >
                                    {{ campaign.payment_attention.label }} ·
                                    {{ campaign.payment_attention.count }}
                                </p>
                                <p
                                    v-if="
                                        campaign.starts_limit &&
                                        campaign.entry_mode !==
                                            'reusable_payment_qr'
                                    "
                                    class="mt-1 text-xs text-slate-500 dark:text-slate-400"
                                >
                                    Limit:
                                    {{ campaign.usage_count }} /
                                    {{ campaign.starts_limit }} starts
                                </p>
                            </div>
                            <div
                                class="text-xs text-slate-600 dark:text-slate-300"
                            >
                                <p
                                    class="font-semibold text-slate-800 dark:text-slate-100"
                                >
                                    {{ campaignExposure(campaign) }}
                                </p>
                                <p>
                                    {{
                                        campaign.expires_at
                                            ? `Ends ${updatedRelativeTime(campaign.expires_at)}`
                                            : 'No end date'
                                    }}
                                </p>
                                <p class="mt-1">
                                    {{
                                        campaign.entry_mode ===
                                        'reusable_payment_qr'
                                            ? 'Payment QR Ph'
                                            : campaign.usage_label
                                    }}
                                </p>
                                <div
                                    v-if="campaign.payment_monitoring"
                                    class="mt-2 flex min-w-0 items-center gap-2"
                                    :data-testid="`campaign-payment-monitoring-${campaign.reference}`"
                                >
                                    <span
                                        class="inline-flex shrink-0 rounded-full px-2 py-1 font-semibold"
                                        :class="
                                            paymentMonitoringClasses(campaign)
                                        "
                                    >
                                        {{ paymentMonitoringLabel(campaign) }}
                                    </span>
                                    <button
                                        type="button"
                                        class="truncate font-semibold text-cyan-700 underline-offset-2 hover:underline dark:text-cyan-300"
                                        :data-testid="`campaign-payment-monitoring-manage-${campaign.reference}`"
                                        @click="openPaymentMonitoring(campaign)"
                                    >
                                        Manage
                                    </button>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2 xl:grid">
                                <button
                                    v-if="
                                        campaign.entry_mode ===
                                            'reusable_payment_qr' &&
                                        !campaign.payment_qr
                                    "
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-cyan-700 px-3 py-2 text-xs font-semibold text-white hover:bg-cyan-600 disabled:opacity-60"
                                    :disabled="endpointPaymentQrForm.processing"
                                    :data-testid="`campaign-payment-qr-provision-${campaign.reference}`"
                                    @click="provisionPaymentQr(campaign)"
                                >
                                    <QrCode
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Create QR Ph
                                </button>
                                <button
                                    v-else-if="campaign.payment_qr"
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-cyan-700 px-3 py-2 text-xs font-semibold text-white hover:bg-cyan-600"
                                    :data-testid="`campaign-payment-qr-show-${campaign.reference}`"
                                    @click="openPaymentQrStamp(campaign)"
                                >
                                    <QrCode
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Show Payment QR Ph
                                </button>
                                <Link
                                    v-if="
                                        campaign.entry_mode ===
                                        'reusable_payment_qr'
                                    "
                                    :href="
                                        showPolicyLifecycle.url({
                                            query: {
                                                campaign: campaign.reference,
                                            },
                                        })
                                    "
                                    :data-testid="`campaign-payment-activity-${campaign.reference}`"
                                    class="inline-flex min-h-10 items-center justify-center rounded-xl border border-cyan-200 px-3 py-2 text-xs font-semibold text-cyan-800 dark:border-cyan-900 dark:text-cyan-200"
                                    >View Activity</Link
                                >
                                <label
                                    class="grid gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300"
                                >
                                    Future starts template
                                    <select
                                        :value="
                                            selectedEndpointTemplateId(campaign)
                                        "
                                        class="min-h-10 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-200"
                                        :data-testid="`campaign-endpoint-template-select-${campaign.reference}`"
                                        @change="
                                            selectEndpointTemplate(
                                                campaign,
                                                $event,
                                            )
                                        "
                                    >
                                        <option
                                            v-for="template in payCodeTemplates"
                                            :key="template.id"
                                            :value="template.id"
                                        >
                                            {{ template.name }}
                                        </option>
                                    </select>
                                </label>
                                <button
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-indigo-200 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-60 dark:border-indigo-900 dark:text-indigo-300 dark:hover:bg-indigo-950/40"
                                    :disabled="
                                        endpointTemplateForm.processing ||
                                        !endpointTemplateChanged(campaign)
                                    "
                                    :data-testid="`campaign-endpoint-update-template-${campaign.reference}`"
                                    @click="updateEndpointTemplate(campaign)"
                                >
                                    Update future starts
                                </button>
                                <p
                                    class="text-xs leading-4 text-slate-500 dark:text-slate-400"
                                >
                                    Same public link. Existing Pay Codes do not
                                    change.
                                </p>
                                <button
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold"
                                    :class="
                                        campaign.entry_mode ===
                                        'reusable_payment_qr'
                                            ? 'border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-200'
                                            : 'border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200'
                                    "
                                    :aria-label="`Show QR & Share ${campaign.title} — ${campaign.endpoint_slug}`"
                                    :data-testid="`campaign-endpoint-share-stamp-${campaign.reference}`"
                                    @click="openEndpointStamp(campaign)"
                                >
                                    <QrCode
                                        class="size-4 shrink-0"
                                        aria-hidden="true"
                                    />{{
                                        campaign.entry_mode ===
                                        'reusable_payment_qr'
                                            ? 'Public Link QR & Share'
                                            : 'Show QR & Share'
                                    }}
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200"
                                    :aria-label="`Copy ${campaign.title} endpoint URL — ${campaign.endpoint_slug}`"
                                    @click="
                                        copyEndpointUrl(campaign.public_url)
                                    "
                                >
                                    <Copy
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Copy Link
                                </button>
                                <button
                                    v-if="campaign.status === 'active'"
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-amber-200 px-3 py-2 text-xs font-semibold text-amber-700 hover:bg-amber-50 disabled:opacity-60 dark:border-amber-900 dark:text-amber-300 dark:hover:bg-amber-950/40"
                                    :disabled="endpointStatusForm.processing"
                                    :data-testid="`campaign-endpoint-pause-${campaign.reference}`"
                                    @click="pauseEndpointCampaign(campaign)"
                                >
                                    <PauseCircle
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Pause
                                </button>
                                <button
                                    v-else-if="campaign.status === 'paused'"
                                    type="button"
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-emerald-200 px-3 py-2 text-xs font-semibold text-emerald-700 hover:bg-emerald-50 disabled:opacity-60 dark:border-emerald-900 dark:text-emerald-300 dark:hover:bg-emerald-950/40"
                                    :disabled="endpointStatusForm.processing"
                                    :data-testid="`campaign-endpoint-resume-${campaign.reference}`"
                                    @click="resumeEndpointCampaign(campaign)"
                                >
                                    <RotateCcw
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Resume
                                </button>
                            </div>
                        </article>
                    </div>
                </div>

                <form
                    class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900"
                    data-testid="campaign-endpoint-create-form"
                    @submit.prevent="createEndpointCampaign"
                >
                    <div class="flex items-center gap-2">
                        <Link2
                            class="size-4 text-slate-500 dark:text-slate-400"
                            aria-hidden="true"
                        />
                        <div>
                            <p
                                class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400"
                            >
                                New Endpoint
                            </p>
                            <h2
                                class="mt-0.5 text-base font-semibold text-slate-950 dark:text-slate-50"
                            >
                                Create from Template
                            </h2>
                        </div>
                    </div>
                    <p
                        class="mt-2 text-sm leading-5 text-slate-600 dark:text-slate-300"
                    >
                        The selected Pay Code template remains the source of
                        truth. This campaign only adds a public entry point,
                        limits, and availability.
                    </p>

                    <div
                        v-if="payCodeTemplates.length === 0"
                        class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-900/70 dark:bg-amber-950/30 dark:text-amber-200"
                    >
                        Save a Pay Code template in Quick Generate before
                        creating an endpoint campaign.
                    </div>

                    <div v-else class="mt-4 grid gap-3">
                        <label
                            class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                        >
                            Campaign name
                            <input
                                v-model="endpointForm.title"
                                type="text"
                                maxlength="120"
                                placeholder="Insurance application"
                                class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                            />
                            <span
                                v-if="endpointForm.errors.title"
                                class="text-xs font-normal text-rose-600 dark:text-rose-300"
                                >{{ endpointForm.errors.title }}</span
                            >
                        </label>

                        <label
                            class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                        >
                            Pay Code template
                            <select
                                v-model="endpointForm.pay_code_template_id"
                                class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                            >
                                <option
                                    v-for="template in payCodeTemplates"
                                    :key="template.id"
                                    :value="template.id"
                                >
                                    {{ template.name }}
                                </option>
                            </select>
                            <span
                                class="text-xs font-normal text-slate-500 dark:text-slate-400"
                            >
                                {{
                                    selectedTemplate()
                                        ? templateSummary(
                                              selectedTemplate() ?? null,
                                          )
                                        : 'Choose a template'
                                }}
                            </span>
                            <span
                                v-if="endpointForm.errors.pay_code_template_id"
                                class="text-xs font-normal text-rose-600 dark:text-rose-300"
                                >{{
                                    endpointForm.errors.pay_code_template_id
                                }}</span
                            >
                        </label>

                        <label
                            class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                        >
                            Campaign usage
                            <select
                                v-model="endpointForm.usage_key"
                                class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                            >
                                <option
                                    v-for="profile in usageProfiles"
                                    :key="profile.key"
                                    :value="profile.key"
                                >
                                    {{ profile.label }}
                                </option>
                            </select>
                            <span
                                class="text-xs font-normal text-slate-500 dark:text-slate-400"
                            >
                                {{
                                    selectedUsageProfile()?.description ||
                                    'Operator-defined endpoint campaign.'
                                }}
                            </span>
                        </label>

                        <div class="grid gap-2">
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Fixed amount per payment (₱)
                                <input
                                    v-model="endpointForm.collection_amount"
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    class="rounded-lg border px-3 py-2"
                                />
                                <span class="text-xs font-normal">Optional. Set an amount to collect on one reusable QR and assign each confirmed payment by name.</span>
                                <span v-if="endpointForm.errors.collection_amount" class="text-xs text-red-600">{{ endpointForm.errors.collection_amount }}</span>
                            </label>
                            <label v-if="Number(endpointForm.collection_amount) > 0" class="grid gap-1">
                                <span>
                                    <input v-model="endpointForm.settlement_pay_code" type="checkbox" :true-value="true" :false-value="null" />
                                    Issue a Settlement Pay Code per payment
                                </span>
                            </label>
                            <label v-if="Number(endpointForm.collection_amount) > 0 && endpointForm.settlement_pay_code" class="grid gap-1">
                                GCash proceeds destination (optional)
                                <input v-model="endpointForm.settlement_destination" class="rounded-lg border px-2 py-1" placeholder="instapay.gcash.mobile:09…" />
                                <span class="text-xs">Leave blank to credit Client Funds.</span>
                                <span v-if="endpointForm.errors.settlement_destination" role="alert">{{ endpointForm.errors.settlement_destination }}</span>
                            </label>
                            <label v-if="Number(endpointForm.collection_amount) > 0" class="grid gap-1">
                                Claim delivery
                                <select v-model="endpointForm.claim_delivery" class="rounded-lg border px-2 py-1">
                                    <option value="">Automatic SMS + Share</option>
                                    <option value="share_only">Share only</option>
                                </select>
                                <span v-if="endpointForm.errors.claim_delivery" role="alert" class="text-xs text-red-600">{{ endpointForm.errors.claim_delivery }}</span>
                            </label>
                            <label v-if="Number(endpointForm.collection_amount) > 0" class="grid gap-1">
                                QR Ph merchant name (optional)
                                <input v-model="endpointForm.qr_merchant_name" class="rounded-lg border px-2 py-1" />
                                <span class="text-xs font-normal">Leave blank to use your account’s QR Ph name.</span>
                                <span v-if="endpointForm.errors.qr_merchant_name" role="alert" class="text-xs text-red-600">{{ endpointForm.errors.qr_merchant_name }}</span>
                            </label>
                            <template v-if="endpoint_campaign_form?.shirt_claim_enabled">
                                <label class="grid gap-1">
                                    Shirt colors
                                    <input v-model="endpointForm.shirt_colors" placeholder="White, Navy" class="rounded-lg border px-2 py-1" />
                                </label>
                                <label class="grid gap-1">
                                    Shirt sizes
                                    <input v-model="endpointForm.shirt_sizes" placeholder="S, M, L, XL" class="rounded-lg border px-2 py-1" />
                                </label>
                                <label class="grid gap-1">
                                    Default shirt color (optional)
                                    <input v-model="endpointForm.shirt_default_color" placeholder="Blue" class="rounded-lg border px-2 py-1" />
                                </label>
                                <label class="grid gap-1">
                                    Default shirt size (optional)
                                    <input v-model="endpointForm.shirt_default_size" placeholder="XL" class="rounded-lg border px-2 py-1" />
                                </label>
                                <p>Use comma-separated choices. Defaults must be in the matching list. Leave all preferences blank for a name-only claim.</p>
                                <span v-if="endpointForm.errors.shirt_colors || endpointForm.errors.shirt_sizes || endpointForm.errors.shirt_default_color || endpointForm.errors.shirt_default_size" role="alert" class="text-xs text-red-600">
                                    {{ endpointForm.errors.shirt_colors || endpointForm.errors.shirt_sizes || endpointForm.errors.shirt_default_color || endpointForm.errors.shirt_default_size }}
                                </span>
                            </template>
                        </div>

                        <label class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">
                            Endpoint slug
                            <input
                                v-model="endpointForm.endpoint_slug"
                                type="text"
                                maxlength="120"
                                placeholder="insurance-application"
                                class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                            />
                            <span
                                class="text-xs font-normal text-slate-500 dark:text-slate-400"
                            >
                                Leave blank to derive it from the campaign name.
                            </span>
                            <span
                                v-if="endpointForm.errors.endpoint_slug"
                                class="text-xs font-normal text-rose-600 dark:text-rose-300"
                                >{{ endpointForm.errors.endpoint_slug }}</span
                            >
                        </label>

                        <fieldset
                            class="grid gap-2 rounded-xl border border-slate-200 p-3 dark:border-slate-800"
                        >
                            <legend
                                class="px-1 text-xs font-semibold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400"
                            >
                                Capabilities
                            </legend>
                            <label
                                v-for="capability in endpointCapabilities"
                                :key="capability.key"
                                class="flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-200"
                            >
                                <input
                                    v-model="endpointForm.capabilities"
                                    type="checkbox"
                                    :value="capability.key"
                                    class="rounded border-slate-300 text-slate-950 focus:ring-slate-950 dark:border-slate-700 dark:bg-slate-950"
                                />
                                {{ capability.label }}
                            </label>
                        </fieldset>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Max starts
                                <input
                                    v-model.number="endpointForm.starts_limit"
                                    type="number"
                                    min="1"
                                    step="1"
                                    placeholder="100"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Budget cap
                                <input
                                    v-model.number="
                                        endpointForm.budget_cap_minor
                                    "
                                    type="number"
                                    min="0"
                                    step="100"
                                    placeholder="10000"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Start
                                <input
                                    v-model="endpointForm.starts_at"
                                    type="datetime-local"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                End
                                <input
                                    v-model="endpointForm.expires_at"
                                    type="datetime-local"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Daily start
                                <input
                                    v-model="endpointForm.daily_window_start"
                                    type="time"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                            <label
                                class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
                            >
                                Daily end
                                <input
                                    v-model="endpointForm.daily_window_end"
                                    type="time"
                                    class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm outline-none transition focus:border-slate-950 focus:ring-2 focus:ring-slate-950/10 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-50 dark:focus:border-slate-100 dark:focus:ring-slate-100/10"
                                />
                            </label>
                        </div>
                    </div>

                    <button
                        type="submit"
                        :disabled="
                            endpointForm.processing ||
                            payCodeTemplates.length === 0
                        "
                        class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-xl bg-slate-950 px-3 py-2.5 text-sm font-semibold text-white transition hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-slate-100 dark:text-slate-950 dark:hover:bg-white"
                    >
                        <QrCode class="size-4" aria-hidden="true" />
                        {{
                            endpointForm.processing
                                ? 'Creating…'
                                : 'Create Endpoint Campaign'
                        }}
                    </button>
                </form>
            </section>
        </main>
        <CockpitCampaignIntakeDialog
            v-if="Object.keys(props.active_intake ?? {}).length > 0"
            :intake="props.active_intake as never"
        />

        <div
            v-if="selectedEndpointStamp"
            class="fixed inset-0 z-[100] flex items-end justify-center bg-slate-950/60 p-3 backdrop-blur-sm sm:items-center"
            role="presentation"
            data-testid="campaign-endpoint-stamp-overlay"
            @click.self="closeEndpointStamp"
        >
            <section
                ref="endpointDialog"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="`campaign-endpoint-stamp-title-${selectedEndpointStamp.reference}`"
                class="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-3xl bg-white p-4 shadow-2xl outline-none dark:bg-slate-950"
                :data-testid="`campaign-endpoint-stamp-modal-${selectedEndpointStamp.reference}`"
                tabindex="-1"
                @keydown.esc="closeEndpointStamp"
                @keydown.tab="trapEndpointFocus"
            >
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p
                            class="text-[0.65rem] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
                        >
                            Endpoint Campaign Stamp
                        </p>
                        <h2
                            :id="`campaign-endpoint-stamp-title-${selectedEndpointStamp.reference}`"
                            class="mt-1 text-lg font-semibold text-slate-950 dark:text-slate-50"
                        >
                            {{ selectedEndpointStamp.title }}
                        </h2>
                        <p
                            class="mt-1 text-sm leading-5 text-slate-500 dark:text-slate-400"
                        >
                            Ready to print, post, send, or advertise.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="inline-flex size-9 shrink-0 items-center justify-center rounded-full border border-slate-200 text-slate-500 transition hover:bg-slate-50 dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-900"
                        aria-label="Close endpoint stamp"
                        data-testid="campaign-endpoint-stamp-close"
                        @click="closeEndpointStamp"
                    >
                        <X class="size-4" aria-hidden="true" />
                    </button>
                </div>

                <CockpitCampaignEndpointStamp
                    :campaign="selectedEndpointStamp"
                    :availability="
                        endpointAvailabilitySummary(selectedEndpointStamp)
                    "
                    :exposure="campaignExposure(selectedEndpointStamp)"
                    :status-class="statusClasses(selectedEndpointStamp.status)"
                    :status-label="display(selectedEndpointStamp.status)"
                />

                <div class="mt-4 grid gap-2 sm:grid-cols-2">
                    <button
                        type="button"
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-800 dark:text-slate-200 dark:hover:bg-slate-900"
                        data-testid="campaign-endpoint-stamp-copy"
                        @click="
                            copyEndpointUrl(selectedEndpointStamp.public_url)
                        "
                    >
                        <Copy class="size-4" aria-hidden="true" />
                        Copy link
                    </button>
                    <a
                        :href="selectedEndpointStamp.public_url"
                        target="_blank"
                        rel="noreferrer"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-slate-950 px-3 py-2.5 text-sm font-semibold text-white transition hover:bg-slate-800 dark:bg-slate-100 dark:text-slate-950 dark:hover:bg-white"
                        data-testid="campaign-endpoint-stamp-open"
                    >
                        <Globe2 class="size-4" aria-hidden="true" />
                        Open endpoint
                    </a>
                </div>
            </section>
        </div>

        <div
            v-if="selectedMonitoringCampaign?.payment_monitoring"
            class="fixed inset-0 z-[115] flex items-end justify-center bg-slate-950/70 p-3 backdrop-blur-sm sm:items-center"
            role="presentation"
            data-testid="campaign-payment-monitoring-overlay"
            @click.self="closePaymentMonitoring"
        >
            <section
                role="dialog"
                aria-modal="true"
                aria-label="Payment monitoring"
                class="w-full max-w-md rounded-3xl bg-white p-5 shadow-2xl dark:bg-slate-950"
                @keydown.esc="closePaymentMonitoring"
            >
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p
                            class="text-xs font-semibold uppercase tracking-[0.16em] text-cyan-700 dark:text-cyan-300"
                        >
                            Payment Monitoring
                        </p>
                        <h2
                            class="mt-1 truncate text-lg font-semibold text-slate-950 dark:text-white"
                        >
                            {{ selectedMonitoringCampaign.title }}
                        </h2>
                    </div>
                    <button
                        type="button"
                        class="inline-flex size-9 shrink-0 items-center justify-center rounded-full border border-slate-200 dark:border-slate-800"
                        aria-label="Close payment monitoring"
                        @click="closePaymentMonitoring"
                    >
                        <X class="size-4" aria-hidden="true" />
                    </button>
                </div>

                <div
                    class="mt-4 grid grid-cols-2 gap-2 rounded-2xl bg-slate-50 p-3 text-sm dark:bg-slate-900"
                >
                    <div>
                        <p class="text-xs text-slate-500">Status</p>
                        <p class="font-semibold text-slate-900 dark:text-white">
                            {{
                                paymentMonitoringLabel(
                                    selectedMonitoringCampaign,
                                )
                            }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">Last checked</p>
                        <p class="font-semibold text-slate-900 dark:text-white">
                            {{
                                selectedMonitoringCampaign.payment_monitoring
                                    .last_checked_at
                                    ? updatedRelativeTime(
                                          selectedMonitoringCampaign
                                              .payment_monitoring
                                              .last_checked_at,
                                      )
                                    : 'Not yet'
                            }}
                        </p>
                    </div>
                </div>

                <p
                    v-if="
                        selectedMonitoringCampaign.payment_monitoring
                            .control_mode === 'paused' &&
                        !canStartPaymentMonitoring(selectedMonitoringCampaign)
                    "
                    class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                    data-testid="campaign-payment-monitoring-unavailable"
                >
                    Background payment checks are not ready. The QR can still be
                    displayed, but new payments will not appear automatically.
                </p>
                <p
                    v-else
                    class="mt-4 text-sm leading-6 text-slate-600 dark:text-slate-300"
                >
                    {{
                        selectedMonitoringCampaign.payment_monitoring
                            .control_mode === 'live'
                            ? 'Pause automatic checks for this QR. Existing payment evidence remains unchanged.'
                            : 'Start bounded automatic checks for this QR only.'
                    }}
                </p>

                <p
                    v-if="paymentMonitoringErrors.payment_monitoring"
                    class="mt-3 text-sm font-medium text-rose-700 dark:text-rose-300"
                >
                    {{ paymentMonitoringErrors.payment_monitoring }}
                </p>

                <div class="mt-5 grid grid-cols-2 gap-2">
                    <button
                        type="button"
                        class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-700 dark:border-slate-800 dark:text-slate-200"
                        @click="closePaymentMonitoring"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        class="rounded-xl bg-cyan-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-cyan-600 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="
                            paymentMonitoringForm.processing ||
                            (selectedMonitoringCampaign.payment_monitoring
                                .control_mode === 'paused' &&
                                !canStartPaymentMonitoring(
                                    selectedMonitoringCampaign,
                                ))
                        "
                        data-testid="campaign-payment-monitoring-submit"
                        @click="updatePaymentMonitoring"
                    >
                        {{
                            selectedMonitoringCampaign.payment_monitoring
                                .control_mode === 'live'
                                ? 'Pause Monitoring'
                                : 'Start Monitoring'
                        }}
                    </button>
                </div>
            </section>
        </div>

        <div
            v-if="selectedPaymentQrStamp?.payment_qr"
            class="fixed inset-0 z-[110] flex items-end justify-center bg-slate-950/70 p-3 backdrop-blur-sm sm:items-center"
            role="presentation"
            data-testid="campaign-payment-qr-overlay"
            @click.self="closePaymentQrStamp"
        >
            <section
                role="dialog"
                aria-modal="true"
                aria-label="Campaign payment QR Ph"
                class="max-h-[94vh] w-full max-w-2xl overflow-y-auto rounded-3xl bg-white p-4 shadow-2xl dark:bg-slate-950"
                @keydown.esc="closePaymentQrStamp"
            >
                <div class="flex justify-end print:hidden">
                    <button
                        type="button"
                        class="inline-flex size-9 items-center justify-center rounded-full border border-slate-200 dark:border-slate-800"
                        aria-label="Close payment QR Ph"
                        @click="closePaymentQrStamp"
                    >
                        <X class="size-4" aria-hidden="true" />
                    </button>
                </div>
                <div
                    v-if="selectedPaymentQrStamp.payment_monitoring"
                    class="mb-3 rounded-2xl border p-3 text-sm"
                    :class="
                        selectedPaymentQrStamp.payment_monitoring.status ===
                        'live'
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200'
                            : 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200'
                    "
                    data-testid="campaign-payment-qr-monitoring-readiness"
                >
                    <strong>
                        Payment monitoring:
                        {{ paymentMonitoringLabel(selectedPaymentQrStamp) }}
                    </strong>
                    <span
                        v-if="
                            selectedPaymentQrStamp.payment_monitoring.status !==
                            'live'
                        "
                    >
                        · This QR is displayable, but new payments will not
                        appear automatically.
                    </span>
                </div>
                <CockpitCampaignPaymentQrStamp
                    :campaign="{ ...selectedPaymentQrStamp, payment_qr: selectedPaymentQrStamp.payment_qr }"
                />
            </section>
        </div>
    </CockpitLayout>
</template>
