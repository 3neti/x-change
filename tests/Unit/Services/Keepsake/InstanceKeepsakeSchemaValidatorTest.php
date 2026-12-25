<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeCrypto;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeRelationships;
use LBHurtado\XChange\Services\Keepsake\InstanceKeepsakeSchemaValidator;
use LBHurtado\XChange\Services\Keepsake\VerifyInstanceKeepsakeArchive;

it('accepts an inert account invitation blueprint', function () {
    $contents = json_encode([
        'schema' => 'x-change.instance-keepsake.account-invitations.v1',
        'inert' => true,
        'importer_included' => false,
        'invitations' => [[
            'reference' => 'account-000001',
            'profile' => ['name' => 'Keepsake User', 'email' => null, 'mobile' => null],
            'desired_state' => 'pending',
            'enabled' => false,
            'requires_reverification' => true,
            'credentials_included' => false,
            'authority_included' => false,
            'financial_state_included' => false,
        ]],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => app(InstanceKeepsakeSchemaValidator::class)->validate(
        'blueprint/account-invitations.json',
        $contents,
    ))->not->toThrow(InstanceKeepsakeException::class);
});

it('rejects unknown blueprint fields', function () {
    $contents = json_encode([
        'schema' => 'x-change.instance-keepsake.pay-code-templates.v1',
        'inert' => true,
        'original_codes_included' => false,
        'templates' => [[
            'reference' => 'template-000001',
            'account_reference' => 'account-000001',
            'name' => 'Safe template',
            'description' => null,
            'base_template_key' => 'scratch',
            'include_amount' => true,
            'include_purpose' => true,
            'instructions_included' => false,
            'requires_review' => true,
            'unexpected' => 'not allowed',
        ]],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => app(InstanceKeepsakeSchemaValidator::class)->validate(
        'blueprint/pay-code-templates.json',
        $contents,
    ))->toThrow(InstanceKeepsakeException::class);
});

it('rejects financial state in a bootstrap blueprint', function () {
    $contents = json_encode([
        'schema' => 'x-change.instance-keepsake.account-invitations.v1',
        'inert' => true,
        'importer_included' => false,
        'invitations' => [['client_funds_minor' => 50000]],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => app(InstanceKeepsakeSchemaValidator::class)->validate(
        'blueprint/account-invitations.json',
        $contents,
    ))->toThrow(InstanceKeepsakeException::class, 'forbidden field');
});

it('rejects a raw Pay Code bearer credential', function () {
    $contents = json_encode([
        'schema' => 'x-change.instance-keepsake.pay-codes.v1',
        'issued_codes_are_historical_only' => true,
        'pay_codes' => [[
            'reference' => 'pay-code-000001',
            'account_reference' => 'account-000001',
            'code' => 'ABCD',
            'state' => 'active',
            'amount_minor' => 100,
            'currency' => 'PHP',
            'created_at' => null,
            'expires_at' => null,
            'redeemed_at' => null,
            'historical_only' => true,
            'restorable' => false,
        ]],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => app(InstanceKeepsakeSchemaValidator::class)->validate(
        'snapshot/pay-codes.json',
        $contents,
    ))->toThrow(InstanceKeepsakeException::class);
});

it('ships parseable versioned JSON schemas', function () {
    $schemas = glob(dirname(__DIR__, 4).'/resources/schemas/instance-keepsake/*.json') ?: [];

    expect($schemas)->not->toBeEmpty();

    foreach ($schemas as $schema) {
        expect(json_decode((string) file_get_contents($schema), true, flags: JSON_THROW_ON_ERROR))
            ->toBeArray()
            ->toHaveKey('$schema');
    }
});

it('prevents inconsistent historical snapshots from being linked', function (string $change): void {
    $code = 'pay-code-000001';
    $path = "snapshot/evidence/$code/claim-000001/selfie.jpg";
    $entry = ['path' => $path, 'sha256' => str_repeat('a', 64), 'size' => 3, 'mime_type' => 'image/jpeg'];
    $entries = [$path => $entry];
    $documents = [
        'pay-codes' => ['pay_codes' => [['reference' => $code], ['reference' => 'pay-code-000002']]],
        'redemptions' => ['records' => [['voucher' => $code, 'reference' => 'claim-000001', 'claim_number' => 1, 'redeemer' => 'redeemer-000001']]],
        'redeemer-contacts' => ['records' => [['reference' => 'redeemer-000001', 'mobile' => '639171234567']]],
        'claim-evidence' => ['records' => [['archive_path' => $path, 'requirement' => 'selfie', 'source' => 'durable', ...$entry]]],
    ];
    $validator = app(InstanceKeepsakeRelationships::class);
    $validator->validate($documents, $entries, 0);
    switch ($change) {
        case 'wrong owner':$documents['redemptions']['records'][0]['voucher'] = 'pay-code-000002';
            break;
        case 'missing contact':unset($documents['redeemer-contacts']);
            break;
        case 'duplicate claim':$documents['redemptions']['records'][] = $documents['redemptions']['records'][0];
            break;
        case 'orphan image':$documents['claim-evidence']['records'] = [];
            break;
        case 'hash mismatch':$entries[$path]['sha256'] = str_repeat('b', 64);
            break;
        case 'missing file':$entries = [];
            break;
        case 'orphan contact':$documents['redemptions']['records'][0]['redeemer'] = null;
            break;
        case 'swapped stamp':
            $stamp = 'snapshot/stamps/pay-code-000002.png';
            $entries[$stamp] = ['path' => $stamp, 'mime_type' => 'image/png', 'sha256' => $entry['sha256'], 'size' => 3];
            $documents['stamp-artifacts'] = ['records' => [['voucher' => $code, 'archive_path' => $stamp, 'sha256' => $entry['sha256']], ['voucher' => 'pay-code-000002', 'archive_path' => null, 'sha256' => null]], 'omissions' => []];
            break;
    }
    expect(fn () => $validator->validate($documents, $entries, 0))->toThrow(InstanceKeepsakeException::class);
})->with(['wrong owner', 'missing contact', 'duplicate claim', 'orphan image', 'hash mismatch', 'missing file', 'orphan contact', 'swapped stamp']);

it('rejects unlisted encrypted ZIP contents before extracting any files', function (): void {
    $crypto = app(InstanceKeepsakeCrypto::class);
    $keys = $crypto->generateKeyPair();
    $dir = sys_get_temp_dir().'/test-keepsake-'.bin2hex(random_bytes(12));
    mkdir($dir, 0700);
    try {
        file_put_contents("$dir/key", $keys['keypair']);
        $manifest = json_encode(['schema' => 'x-change.instance-keepsake.manifest.v1', 'created_at' => now()->toIso8601String(), 'observed_at' => now()->toIso8601String(), 'plan_hash' => str_repeat('a', 64), 'package_version' => 'test', 'complete' => true, 'omission_count' => 0, 'encrypted' => true, 'restoration_authority' => false, 'entries' => []], JSON_THROW_ON_ERROR);
        $zip = new ZipArchive;
        $zip->open("$dir/test.zip", ZipArchive::CREATE);
        $zip->addFromString('manifest.json', $manifest);
        $zip->addFromString('manifest.sha256', hash('sha256', $manifest)."  manifest.json\n");
        $zip->addFromString('snapshot/unlisted.json', '{}');
        $zip->close();
        $crypto->encrypt("$dir/test.zip", "$dir/test.xck", $keys['public_key']);
        expect(fn () => app(VerifyInstanceKeepsakeArchive::class)->handle("$dir/test.xck", "$dir/key", hash_file('sha256', "$dir/test.xck"), "$dir/extracted"))->toThrow(InstanceKeepsakeException::class, 'Unexpected or duplicate ZIP entry');
        expect(is_dir("$dir/extracted"))->toBeFalse();
    } finally {
        File::deleteDirectory($dir);
    }
});

it('preserves image-free attempts and requires explicit reporting for absent stamp files', function (): void {
    $validator = app(InstanceKeepsakeRelationships::class);
    $code = 'pay-code-000001';
    $documents = [
        'pay-codes' => ['pay_codes' => [['reference' => $code]]],
        'redemptions' => ['records' => [['voucher' => $code, 'reference' => 'claim-000001', 'claim_number' => 1, 'redeemer' => null]]],
        'stamp-artifacts' => ['records' => [['voucher' => $code, 'sha256' => str_repeat('b', 64), 'archive_path' => null]], 'omissions' => [['reference' => $code, 'reason' => 'stamp-artifacts_unavailable']]],
    ];
    $validator->validate($documents, [], 1);
    expect(fn () => $validator->validate($documents, [], 0))->toThrow(InstanceKeepsakeException::class);
    $documents['stamp-artifacts']['omissions'] = [];
    expect(fn () => $validator->validate($documents, [], 0))->toThrow(InstanceKeepsakeException::class);
});

it('rejects unnormalized contacts and additional private fields', function (): void {
    foreach ([['mobile' => '09171234567'], ['mobile' => '639171234567', 'email' => 'unwanted@example.test']] as $contact) {
        $contents = json_encode(['schema' => 'x-change.instance-keepsake.redeemer-contacts.v1', 'records' => [['reference' => 'redeemer-000001', ...$contact]]], JSON_THROW_ON_ERROR);
        expect(fn () => app(InstanceKeepsakeSchemaValidator::class)->validate('snapshot/redeemer-contacts.json', $contents))->toThrow(InstanceKeepsakeException::class);
    }
});
