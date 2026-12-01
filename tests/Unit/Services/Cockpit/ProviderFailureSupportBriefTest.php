<?php

declare(strict_types=1);

use LBHurtado\XChange\Services\Cockpit\ProviderFailureSupportBrief;

it('creates a privacy-safe support brief with actionable guidance', function () {
    $brief = (new ProviderFailureSupportBrief)->make([
        'operation' => 'oauth-token',
        'http_status' => 401,
        'classification' => 'authentication_failed',
        'failed_at' => '2026-12-01T13:19:00+08:00',
    ], '01M8R0P3BZXRAJ1QWHBBB24G8Q', '2026-11-30T10:00:00+08:00');

    expect($brief)
        ->toContain('NetBank authentication is unavailable.')
        ->toContain('Do not pay again')
        ->toContain('01M8R0P3BZXRAJ1QWHBBB24G8Q')
        ->toContain('HTTP status: 401')
        ->not->toContain('password')
        ->not->toContain('secret');
});
