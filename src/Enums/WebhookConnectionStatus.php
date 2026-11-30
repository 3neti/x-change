<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Enums;

enum WebhookConnectionStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
}
