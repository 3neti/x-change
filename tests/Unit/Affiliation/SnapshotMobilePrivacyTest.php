<?php

declare(strict_types=1);

use LBHurtado\XChange\Support\Affiliation\SnapshotMobilePrivacy;

it('does not mistake a mobile prefix inside a digest for a raw mobile', function (): void {
    $digest = str_repeat('a', 28).'0917'.str_repeat('b', 32);
    expect(SnapshotMobilePrivacy::containsRawMobile([['mobile_identity_key' => $digest]], ['09175180722']))->toBeFalse();
});

it('detects a known mobile in local and international forms', function (): void {
    expect(SnapshotMobilePrivacy::containsRawMobile([['mobile' => '09175180722']], ['+639175180722']))->toBeTrue()
        ->and(SnapshotMobilePrivacy::containsRawMobile([['mobile' => '+639175180722']], ['09175180722']))->toBeTrue()
        ->and(SnapshotMobilePrivacy::containsRawMobile([['mobile' => '+63 917 518 0722']], ['09175180722']))->toBeTrue();
});
