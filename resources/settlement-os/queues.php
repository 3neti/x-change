<?php

declare(strict_types=1);

use LBHurtado\XChange\Jobs\Campaigns\AdvanceCampaignPaymentLifecycleJob;
use LBHurtado\XChange\Jobs\Campaigns\CompleteAutomaticDemonstrationPolicyJob;
use LBHurtado\XChange\Jobs\Campaigns\ConvergeCampaignFeedbackDeliveryJob;
use LBHurtado\XChange\Jobs\Campaigns\CreditCollectionCampaignProceedsJob;
use LBHurtado\XChange\Jobs\Campaigns\DispatchCampaignFeedbackJob;
use LBHurtado\XChange\Jobs\Campaigns\SendDemonstrationPolicySummaryJob;
use LBHurtado\XChange\Jobs\Checkout\LinkSettledCheckoutContactJob;
use LBHurtado\XChange\Jobs\Commercial\ReconcilePartnerCommissionPayoutBatchJob;
use LBHurtado\XChange\Jobs\Execution\DeliverVoucherEvent;
use LBHurtado\XChange\Jobs\Feedback\DeliverQueuedFeedbackSmsJob;
use LBHurtado\XChange\Jobs\Funding\PayApprovedFundingRequestJob;
use LBHurtado\XChange\Jobs\Funding\ReconcileBankTransferFundingRequestJob;
use LBHurtado\XChange\Jobs\Funding\ResumeOnDemandPayCodeIssuanceJob;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Jobs\Funding\VerifyFundingIntentJob;
use LBHurtado\XChange\Jobs\Funding\VerifyFundingWebhookReceiptJob;
use LBHurtado\XChange\Jobs\MachineSale\DeliverMachineSaleAuthorizationJob;
use LBHurtado\XChange\Jobs\Onboarding\SendPublicAutoRegistrationSmsJob;
use LBHurtado\XChange\Jobs\Payment\DeliverPartnerPaymentEvent;
use LBHurtado\XChange\Jobs\Payment\MonitorPaymentAttemptJob;
use LBHurtado\XChange\Jobs\Payment\ProcessSettledPaymentJob;
use LBHurtado\XChange\Jobs\Payment\QueueIssuedPayCodeSmsJob;
use LBHurtado\XChange\Jobs\Payment\ReconcileValueFlowPayoutJob;
use LBHurtado\XChange\Jobs\Payment\RecordMachinePaymentWorkerHeartbeatJob;
use LBHurtado\XChange\Jobs\Payment\RecoverSettledPayerIdentityJob;
use LBHurtado\XChange\Jobs\Payment\VerifyAdditionalQrPaymentJob;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Jobs\Provisioning\DeliverProvisioningOfferJob;
use LBHurtado\XChange\Jobs\Redemption\DispatchVoucherRedemptionFeedbackJob;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveReturnJob;
use LBHurtado\XChange\Jobs\Reserve\PrepareReserveReturnJob;
use LBHurtado\XChange\Jobs\Reserve\ProcessRevenueSweepRequest;
use LBHurtado\XChange\Jobs\SubmitValueFlowPayout;

return [
    'schema' => 'settlement-os.queue-topology.v1',
    'package' => '3neti/x-change',
    'lanes' => [
        'funding' => [
            'queue' => 'x-change-funding',
            'criticality' => 'financial',
            'ordering' => 'subject-serialized',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 60,
                'tries' => 1,
                'backoff' => [30, 120, 300, 900],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:funding'],
            'jobs' => [
                AdvanceCampaignPaymentLifecycleJob::class => [],
                CreditCollectionCampaignProceedsJob::class => [],
                ReconcilePartnerCommissionPayoutBatchJob::class => [
                    'configuration_key' => 'x-change.commercial.operations.queue',
                ],
                PayApprovedFundingRequestJob::class => [],
                ReconcileBankTransferFundingRequestJob::class => [],
                SyncStandingFundingAddressJob::class => [],
                VerifyFundingIntentJob::class => [],
                VerifyFundingWebhookReceiptJob::class => [],
                MonitorPaymentAttemptJob::class => [],
                ReconcileValueFlowPayoutJob::class => [],
                VerifyAdditionalQrPaymentJob::class => [],
                VerifyPaymentAttemptJob::class => [],
                SubmitValueFlowPayout::class => [],
            ],
        ],
        'feedback' => [
            'queue' => 'x-change-feedback',
            'criticality' => 'communication',
            'ordering' => 'independent',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => false,
            'recommended' => [
                'timeout' => 60,
                'tries' => 3,
                'backoff' => [10, 60, 300],
                'max_processes' => 2,
            ],
            'tags' => ['package:x-change', 'lane:feedback'],
            'jobs' => [
                CompleteAutomaticDemonstrationPolicyJob::class => [
                    'configuration_key' => 'x-change.redemption.feedback.queue',
                ],
                ConvergeCampaignFeedbackDeliveryJob::class => [],
                DispatchCampaignFeedbackJob::class => [],
                SendDemonstrationPolicySummaryJob::class => [
                    'configuration_key' => 'x-change.redemption.feedback.queue',
                ],
                DeliverQueuedFeedbackSmsJob::class => [
                    'configuration_key' => 'x-change.redemption.feedback.queue',
                ],
                SendPublicAutoRegistrationSmsJob::class => [
                    'configuration_key' => 'x-change.redemption.feedback.queue',
                ],
                ProcessSettledPaymentJob::class => [],
                QueueIssuedPayCodeSmsJob::class => [],
                RecoverSettledPayerIdentityJob::class => [],
                DeliverProvisioningOfferJob::class => [],
                DispatchVoucherRedemptionFeedbackJob::class => [
                    'configuration_key' => 'x-change.redemption.feedback.queue',
                ],
            ],
        ],
        'partner-payments' => [
            'queue' => 'partner-payments',
            'criticality' => 'integration',
            'ordering' => 'subject-serialized',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 60,
                'tries' => 5,
                'backoff' => [30, 120, 300, 900],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:partner-payments'],
            'jobs' => [
                DeliverPartnerPaymentEvent::class => [
                    'configuration_key' => 'x-change.partner_api.payment_events.queue',
                ],
            ],
        ],
        'voucher-events' => [
            'queue' => 'voucher-events',
            'criticality' => 'integration',
            'ordering' => 'subject-serialized',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 30,
                'tries' => 1,
                'backoff' => [30, 120, 300, 900],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:voucher-events'],
            'jobs' => [
                DeliverVoucherEvent::class => [
                    'configuration_key' => 'x-change.execution_events.queue',
                ],
            ],
        ],
        'machine-sales' => [
            'queue' => 'x-change-machine-sales',
            'criticality' => 'integration',
            'ordering' => 'subject-serialized',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 30,
                'tries' => 0,
                'backoff' => [30, 120, 300, 900],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:machine-sales'],
            'jobs' => [
                DeliverMachineSaleAuthorizationJob::class => [],
            ],
        ],
        'machine-payments' => [
            'queue' => 'x-change-machine-payments',
            'criticality' => 'financial',
            'ordering' => 'independent',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 60,
                'tries' => 1,
                'backoff' => [10, 30, 120],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:machine-payments'],
            'jobs' => [
                RecordMachinePaymentWorkerHeartbeatJob::class => [
                    'configuration_key' => 'x-change.machine_sales.fast_verification.queue',
                ],
            ],
        ],
        'issuance' => [
            'queue' => 'x-change-issuance',
            'criticality' => 'financial',
            'ordering' => 'subject-serialized',
            'idempotency_required' => true,
            'durable_recovery_required' => true,
            'explicit_commissioning' => true,
            'recommended' => [
                'timeout' => 60,
                'tries' => 5,
                'backoff' => [5, 15, 45, 120],
                'max_processes' => 1,
            ],
            'tags' => ['package:x-change', 'lane:issuance'],
            'jobs' => [
                AdvanceReserveIssuanceJob::class => [
                    'configuration_key' => 'x-change.reserve_transfer.queue',
                ],
                AdvanceReserveReturnJob::class => [
                    'configuration_key' => 'x-change.reserve_transfer.queue',
                ],
                LinkSettledCheckoutContactJob::class => [
                    'configuration_key' => 'x-change.issuance_funding.on_demand.queue',
                ],
                ResumeOnDemandPayCodeIssuanceJob::class => [
                    'configuration_key' => 'x-change.issuance_funding.on_demand.queue',
                ],
                PrepareReserveReturnJob::class => [
                    'configuration_key' => 'x-change.reserve_transfer.queue',
                ],
                ProcessRevenueSweepRequest::class => [
                    'configuration_key' => 'x-change.reserve_transfer.queue',
                ],
            ],
        ],
    ],
];
