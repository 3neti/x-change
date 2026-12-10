<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Enums;

enum PaymentVerificationTrigger: string
{
    case Payer = 'payer';
    case Schedule = 'schedule';
    case MachineFast = 'machine_fast';
    case Webhook = 'webhook';
    case Operator = 'operator';
}
