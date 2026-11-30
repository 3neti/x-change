<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Enums;

enum WebhookConnectionAuthType: string
{
    case None = 'none';
    case HmacSha256 = 'hmac_sha256';
    case Bearer = 'bearer';
}
