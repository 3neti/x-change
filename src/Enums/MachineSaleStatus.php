<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Enums;

enum MachineSaleStatus: string
{
    case Preparing = 'preparing';
    case AwaitingPayment = 'awaiting_payment';
    case PaymentConfirmed = 'payment_confirmed';
    case AuthorizationDelivered = 'authorization_delivered';
    case Dispensed = 'dispensed';
    case DispenseFailed = 'dispense_failed';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
    case Expired = 'expired';
    case ReviewRequired = 'review_required';
}
