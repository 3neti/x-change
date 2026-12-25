<?php

declare(strict_types=1);

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LBHurtado\XChange\Actions\Keepsake\PlanInstanceKeepsakeExport;
use LBHurtado\XChange\Data\Claim\RiderStampArtifactData;
use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;
use LBHurtado\XChange\Http\Middleware\ShareXChangeBranding;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Services\Keepsake\InspectInstanceKeepsakeArchive;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeArchiveWriter;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeCrypto;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeSchemaValidator;
use LBHurtado\XChange\Services\Keepsake\VerifyInstanceKeepsakeArchive;
use LBHurtado\XChange\Tests\Fakes\User;

it('keeps a dry run read only and returns a reusable plan hash', function () {
    Storage::fake('keepsakes');
    config()->set('x-change.instance_keepsake.disk', 'keepsakes');
    $user = User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);
    $updatedAt = $user->updated_at;

    $exitCode = Artisan::call('x-change:instance-keepsake:export', [
        '--all-users' => true,
        '--confirm-sensitive-export' => true,
        '--include' => ['accounts', 'blueprint'],
        '--include-personal-data' => true,
        '--json' => true,
    ]);
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($payload['dry_run'])->toBeTrue()
        ->and($payload['writes_storage'])->toBeFalse()
        ->and($user->refresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and(fakePayoutProvider()->checkStatusCallCount)->toBe(0);

    fakePayoutProvider()->assertNoDisbursementAttempted();
    Storage::disk('keepsakes')->assertDirectoryEmpty('/');
});

it('creates downloads and independently verifies an encrypted keepsake', function () {
    Http::preventStrayRequests();
    Storage::fake('keepsakes');
    config()->set('x-change.instance_keepsake.disk', 'keepsakes');
    config()->set('x-change.instance_keepsake.directory', 'x-change/instance-keepsakes');
    $this->withoutMiddleware(ShareXChangeBranding::class);
    $this->withoutMiddleware(ThrottleRequests::class);
    provisionTestSystemPrincipalForCommissioning();
    $keys = app(InstanceKeepsakeCrypto::class)->generateKeyPair();
    config()->set('x-change.instance_keepsake.public_key', $keys['public_key']);
    $user = User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);
    $planner = app(PlanInstanceKeepsakeExport::class);
    $plan = $planner->handle(
        allUsers: true,
        userIdentifiers: [],
        includes: ['accounts', 'blueprint'],
        includePersonalData: true,
        includeLocationData: false,
        allowIncomplete: false,
        materializeArtifacts: false,
    );
    DB::flushQueryLog();
    DB::enableQueryLog();

    $exitCode = Artisan::call('x-change:instance-keepsake:export', [
        '--all-users' => true,
        '--confirm-sensitive-export' => true,
        '--include' => ['accounts', 'blueprint'],
        '--include-personal-data' => true,
        '--create' => true,
        '--plan-hash' => $plan->hash,
        '--export-reference' => 'before-fresh-test',
        '--authorization-reference' => 'test-authorization-001',
        '--download-user' => $user->email,
        '--json' => true,
    ]);
    expect($exitCode)->toBe(0);
    $created = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $granteeLookup = collect(DB::getQueryLog())
        ->first(fn (array $query): bool => str_contains($query['query'], 'from "users"')
            && in_array($user->email, $query['bindings'], true));

    expect($granteeLookup)->not->toBeNull()
        ->and($granteeLookup['query'])->toContain('"email" = ?')
        ->and($granteeLookup['query'])->not->toContain('"id" = ?');
    DB::disableQueryLog();

    $archivePath = 'x-change/instance-keepsakes/before-fresh-test/instance-keepsake.xck';
    Storage::disk('keepsakes')->assertExists($archivePath);
    $localArchive = tempnam(sys_get_temp_dir(), 'downloaded-keepsake-');
    $privateKey = tempnam(sys_get_temp_dir(), 'keepsake-private-key-');
    file_put_contents($localArchive, Storage::disk('keepsakes')->get($archivePath));
    file_put_contents($privateKey, $keys['keypair']);

    try {
        $verification = app(VerifyInstanceKeepsakeArchive::class)->handle(
            $localArchive,
            $privateKey,
            $created['archive_sha256'],
        );
        expect($verification['status'])->toBe('verified_outside_creation_service')
            ->and($verification['safe_to_reset'])->toBeFalse();
    } finally {
        @unlink($localArchive);
        @unlink($privateKey);
    }

    $storedArchive = Storage::disk('keepsakes')->get($archivePath);
    Storage::disk('keepsakes')->put($archivePath, 'tampered archive');
    $this->actingAs($user)
        ->post('/x/cockpit/instance-keepsakes/before-fresh-test/download')
        ->assertNotFound();
    Storage::disk('keepsakes')->put($archivePath, $storedArchive);

    $this->actingAs($user)
        ->get('/x/cockpit/instance-keepsakes/before-fresh-test/download')
        ->assertSuccessful()
        ->assertSee('Download encrypted archive');

    $this->actingAs($user)
        ->get('/x/cockpit/instance-keepsakes/before-fresh-test/download')
        ->assertSuccessful();

    $this->actingAs($user)
        ->post('/x/cockpit/instance-keepsakes/before-fresh-test/download')
        ->assertSuccessful()
        ->assertHeader('content-type', 'application/octet-stream');

    $this->actingAs($user)
        ->post('/x/cockpit/instance-keepsakes/before-fresh-test/download')
        ->assertNotFound();

    fakePayoutProvider()->assertNoDisbursementAttempted();
    expect(fakePayoutProvider()->checkStatusCallCount)->toBe(0);
});

it('requires explicit bulk confirmation and a matching plan hash', function () {
    User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);

    $this->artisan('x-change:instance-keepsake:export', [
        '--all-users' => true,
        '--include' => ['accounts'],
        '--json' => true,
    ])->expectsOutputToContain('confirmation_required')
        ->assertFailed();

    expect(Artisan::all())->not->toHaveKey('x-change:instance-keepsake:import');
});

it('requires a separate acknowledgement for precise location data', function () {
    $user = User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);

    $this->artisan('x-change:instance-keepsake:export', [
        '--user' => [$user->getKey()],
        '--include' => ['claim-evidence'],
        '--include-location-data' => true,
        '--confirm-sensitive-export' => true,
        '--json' => true,
    ])->expectsOutputToContain('confirmation_required')
        ->assertFailed();
});

it('requires sensitive confirmation whenever claim evidence is in scope', function () {
    $user = User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);

    $this->artisan('x-change:instance-keepsake:export', [
        '--user' => [$user->getKey()],
        '--include' => ['claim-evidence'],
        '--json' => true,
    ])->expectsOutputToContain('confirmation_required')
        ->assertFailed();
});

it('accepts an email selector when the user model has an integer key', function () {
    User::query()->create([
        'name' => 'Keepsake User',
        'email' => 'keepsake@example.test',
        'password' => 'secret',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $exitCode = Artisan::call('x-change:instance-keepsake:export', [
        '--user' => ['keepsake@example.test'],
        '--include' => ['accounts'],
        '--include-personal-data' => true,
        '--confirm-sensitive-export' => true,
        '--json' => true,
    ]);
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $userLookup = collect(DB::getQueryLog())
        ->first(fn (array $query): bool => str_contains($query['query'], 'from "users"')
            && in_array('keepsake@example.test', $query['bindings'], true));
    DB::disableQueryLog();

    expect($exitCode)->toBe(0)
        ->and($payload['users'])->toBe(1)
        ->and($userLookup)->not->toBeNull()
        ->and($userLookup['query'])->toContain('"email" in (?)')
        ->and($userLookup['query'])->not->toContain('"id" in (?)');
});

it('requires separate approval for claimant contact data', function (): void {
    $exit = Artisan::call('x-change:instance-keepsake:export', ['--include' => ['pay-codes', 'redemptions'], '--all-users' => true, '--confirm-sensitive-export' => true, '--include-redeemer-contact-data' => true, '--json' => true]);
    expect($exit)->toBe(1)->and(Artisan::output())->toContain('confirm-redeemer-contact-data');
});

it('separates claimant contacts and successful amounts from unsuccessful attempts', function (): void {
    $v = issueVoucher();
    foreach (['succeeded', 'execution_failed'] as $i => $status) {
        VoucherClaim::query()->create(['voucher_id' => $v->id, 'claim_number' => $i + 1, 'status' => $status, 'claimer_mobile' => $i ? '639171234567' : '09171234567', 'currency' => 'PHP', 'disbursed_amount_minor' => 1200, 'settlement_mode' => 'provider_payout']);
    }
    $planner = app(PlanInstanceKeepsakeExport::class);
    $scope = ['pay-codes', 'redemptions', 'rider-content', 'stamp-artifacts'];
    $preview = $planner->handle(true, [], $scope, false, false, false, false, true);
    $create = $planner->handle(true, [], $scope, false, false, false, true, true);
    expect($preview->hash)->toBe($create->hash)->and($preview->summary()['history']['redemptions'])->toMatchArray(['redeemers' => 1, 'succeeded_minor_PHP' => 1200, 'status_execution_failed' => 1]);
    $private = $planner->handle(true, [], $scope, false, false, false, false);
    expect($private->hash)->not->toBe($preview->hash)->and(json_encode($private))->not->toContain('9171234567');
    foreach ($create->contributions as $section) {
        foreach ($section->snapshotFiles as $path => $contents) {
            app(InstanceKeepsakeSchemaValidator::class)->validate($path, $contents);
        }
    }
});

it('retains stamp metadata without requiring missing originals and reports explicit omissions', function (): void {
    Storage::fake('keepsakes');
    config()->set('x-change.claim.share.artifact.disk', 'keepsakes');
    $v = issueVoucher();
    $metadata = $v->metadata;
    $metadata['rider_stamp_artifact'] = (new RiderStampArtifactData(str_repeat('a', 64), 1200, 630, 'image/png', 'v1', '2026-01-01T00:00:00Z'))->toArray();
    $v->forceFill(['metadata' => $metadata])->save();
    $planner = app(PlanInstanceKeepsakeExport::class);
    $scope = ['pay-codes', 'rider-content'];
    $metadataPlan = $planner->handle(true, [], $scope, false, false, false, false);
    expect($metadataPlan->summary()['history']['rider-content']['stamp_descriptors'])->toBe(1)->and($metadataPlan->omissionCount)->toBe(0);
    $scope[] = 'stamp-artifacts';
    expect(fn () => $planner->handle(true, [], $scope, false, false, false, false))->toThrow(InstanceKeepsakeException::class, 'artwork unavailable');
    expect($planner->handle(true, [], $scope, false, false, true, false)->omissionCount)->toBe(1);
});

it('round trips a verified original stamp and a historical claim through encrypted inspection', function (): void {
    Http::preventStrayRequests();
    $disk = Storage::fake('stamp-test');
    config()->set('x-change.claim.share.artifact.disk', 'stamp-test');
    config()->set('x-change.claim.share.artifact.directory', 'stamps');
    $voucher = issueVoucher();
    VoucherClaim::query()->create(['voucher_id' => $voucher->id, 'claim_number' => 1, 'claim_type' => 'redeem', 'status' => 'succeeded', 'currency' => 'PHP', 'disbursed_amount_minor' => 2500, 'claimer_mobile' => '09171234567']);
    $image = imagecreatetruecolor(1200, 630);
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    $hash = hash('sha256', $bytes);
    $disk->put("stamps/$hash.png", $bytes);
    $metadata = $voucher->metadata;
    $metadata['rider_stamp_artifact'] = (new RiderStampArtifactData($hash, 1200, 630, 'image/png', 'v1', '2026-01-01T00:00:00Z'))->toArray();
    $voucher->forceFill(['metadata' => $metadata])->save();
    $scope = ['pay-codes', 'claim-evidence', 'redemptions', 'rider-content', 'stamp-artifacts'];
    $planner = app(PlanInstanceKeepsakeExport::class);
    $preview = $planner->handle(true, [], $scope, false, false, false, false, true);
    $plan = $planner->handle(true, [], $scope, false, false, false, true, true);
    expect($plan->hash)->toBe($preview->hash)->and($plan->artifactCount)->toBe(1);
    $writer = app(InstanceKeepsakeArchiveWriter::class);
    $keys = app(InstanceKeepsakeCrypto::class)->generateKeyPair();
    $result = $writer->write($plan, $keys['public_key']);
    $key = tempnam(sys_get_temp_dir(), 'synthetic-key-');
    try {
        file_put_contents($key, $keys['keypair']);
        $report = app(InspectInstanceKeepsakeArchive::class)->handle($result['encrypted_path'], $key, $result['archive_sha256']);
        expect($report['inventory'])->toMatchArray(['redemptions' => 1, 'redeemer_contacts' => 1, 'artifact_entries' => 1])->and($report['privacy']['personal_data_present'])->toBeTrue();
    } finally {
        unlink($key);
        $writer->cleanup($result['encrypted_path']);
    }
});
