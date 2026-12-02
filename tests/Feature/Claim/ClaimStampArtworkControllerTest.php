<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use LBHurtado\XChange\Contracts\RiderStampArtworkArtifactStoreContract;
use LBHurtado\XChange\Contracts\VoucherLifecycleServiceContract;

beforeEach(function (): void {
    Storage::fake('local');
});

it('returns immutable artwork only for the matching paid Pay Code', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => [
            'stamp' => [
                'design_id' => 'steampunk',
                'design_version' => 1,
            ],
        ],
    ]));
    $artifacts = app(RiderStampArtworkArtifactStoreContract::class);
    $artifact = $artifacts->materialize($voucher);
    $lifecycle = Mockery::mock(VoucherLifecycleServiceContract::class);
    $lifecycle->shouldReceive('showByCode')->once()->with((string) $voucher->code)->andReturn([
        'operational_status' => ['key' => 'paid'],
    ]);
    $this->app->instance(VoucherLifecycleServiceContract::class, $lifecycle);

    $this->get(route('x-change.claim.artwork.show', [
        'code' => $voucher->code,
        'sha256' => $artifact?->sha256,
    ]))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public, s-maxage=31536000');
});

it('returns 404 when the requested artwork hash does not belong to the paid Pay Code', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => [
            'stamp' => [
                'design_id' => 'steampunk',
                'design_version' => 1,
            ],
        ],
    ]));
    app(RiderStampArtworkArtifactStoreContract::class)->materialize($voucher);
    $lifecycle = Mockery::mock(VoucherLifecycleServiceContract::class);
    $lifecycle->shouldReceive('showByCode')->once()->with((string) $voucher->code)->andReturn([
        'operational_status' => ['key' => 'paid'],
    ]);
    $this->app->instance(VoucherLifecycleServiceContract::class, $lifecycle);

    $this->get(route('x-change.claim.artwork.show', [
        'code' => $voucher->code,
        'sha256' => str_repeat('a', 64),
    ]))->assertNotFound();
});

it('returns 404 for non-paid Pay Code artwork', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => [
            'stamp' => [
                'design_id' => 'steampunk',
                'design_version' => 1,
            ],
        ],
    ]));
    $artifact = app(RiderStampArtworkArtifactStoreContract::class)->materialize($voucher);
    $lifecycle = Mockery::mock(VoucherLifecycleServiceContract::class);
    $lifecycle->shouldReceive('showByCode')->once()->with((string) $voucher->code)->andReturn([
        'operational_status' => ['key' => 'cancelled'],
    ]);
    $this->app->instance(VoucherLifecycleServiceContract::class, $lifecycle);

    $this->get(route('x-change.claim.artwork.show', [
        'code' => $voucher->code,
        'sha256' => $artifact?->sha256,
    ]))->assertNotFound();
});
