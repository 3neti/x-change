<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Enums;

enum CommercialOperatorCapability: string
{
    case ManageOfferings = 'commercial.offerings.manage';
    case CommissionCampaignShirtPricing = 'commercial.campaign_shirts.commission_pricing';
    case CommissionDocumentPricing = 'commercial.documents.commission_pricing';
    case ApproveOfferings = 'commercial.offerings.approve';
    case ViewCommercialControls = 'commercial.controls.view';
    case ManagePartners = 'commercial.partners.manage';
    case ApprovePartners = 'commercial.partners.approve';
    case ReconcileProviderCosts = 'commercial.provider_costs.reconcile';
    case RequestCommissionPayouts = 'commercial.commissions.request';
    case ApproveCommissionPayouts = 'commercial.commissions.approve';
    case ExecuteCommissionPayouts = 'commercial.commissions.execute';
    case PreparePayCodes = 'commercial.pay_codes.prepare';
    case ApprovePayCodes = 'commercial.pay_codes.approve';
}
