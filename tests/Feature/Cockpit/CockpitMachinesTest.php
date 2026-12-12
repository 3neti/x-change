<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LBHurtado\XApi\XApiServiceProvider;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;

it('scopes device listing, replacement and disabling to the owning account', function (): void {
    $this->app->register(XApiServiceProvider::class);
    if (! Schema::hasTable('x_api_machines')) {
        $migration = require InstalledVersions::getInstallPath('3neti/x-api').'/database/migrations/2026_12_08_000001_create_x_api_registry_tables.php';
        $migration->up();
    }

    $owner = actingAsTestUser();
    $other = actingAsTestUser();
    $merchant = DB::table('x_api_merchants')->insertGetId(['merchant_number' => 'test-merchant', 'name' => 'Test merchant']);

    $deviceIds = [];
    foreach (['owned' => $owner, 'other' => $other] as $device => $user) {
        $client = PartnerApiClient::query()->create([
            'reference' => (string) str()->ulid(),
            'oauth_client_id' => 'machine-test-'.$device,
            'name' => 'Approved connection',
            'issuer_type' => $user->getMorphClass(),
            'issuer_id' => (string) $user->getKey(),
            'environment' => 'sandbox',
            'status' => PartnerApiClientStatus::Active,
            'scopes' => ['pay-codes:issue'],
            'mandate' => [],
            'activated_at' => now(),
        ]);
        $deviceIds[$device] = DB::table('x_api_machines')->insertGetId([
            'merchant_id' => $merchant,
            'partner_client_id' => (string) $client->getKey(),
            'environment' => 'test',
            'device_no' => $device,
            'name' => $device,
            'status' => 'active',
        ]);
    }

    foreach ($deviceIds as $device => $id) {
        $clientId = DB::table('x_api_machines')->where('id', $id)->value('partner_client_id');
        MachineSale::query()->create([
            'partner_api_client_id' => $clientId,
            'environment' => 'test',
            'device_no' => $device,
            'order_no' => 'order-'.$device,
            'merchant_no' => 'test-merchant',
            'product_id' => 'coffee',
            'product_name' => 'Coffee',
            'amount_minor' => 1000,
            'currency' => 'PHP',
            'purpose' => 'Test',
            'request_fingerprint' => hash('sha256', $device),
            'callback_profile' => 'test',
            'status' => 'awaiting_payment',
        ]);
    }

    $index = route('x-change.cockpit.machines.index');
    $store = route('x-change.cockpit.machines.store');
    $this->actingAs($owner)->withHeader('X-Inertia', 'true')->get($index)->assertOk()
        ->assertJsonCount(1, 'props.devices')
        ->assertJsonPath('props.devices.0.device_id', 'owned')
        ->assertJsonPath('props.devices.0.last_request.order_reference', 'order-owned')
        ->assertJsonPath('props.devices.0.last_request.status', 'QR generated');
    $this->from($index)->post($store, ['connection_device_id' => $deviceIds['other'], 'device_id' => 'forbidden'])
        ->assertSessionHasErrors('device_id');
    $this->post(route('x-change.cockpit.machines.disable', $deviceIds['other']))->assertNotFound();
    $this->post($store, ['connection_device_id' => $deviceIds['owned'], 'device_id' => 'replacement'])
        ->assertRedirect($index);
    $this->assertDatabaseHas('x_api_machines', ['device_no' => 'owned', 'status' => 'active']);
    $this->assertDatabaseHas('x_api_machines', ['device_no' => 'replacement', 'status' => 'active']);
    $this->assertDatabaseCount('x_api_products', 0);
    $this->post(route('x-change.cockpit.machines.disable', $deviceIds['owned']))->assertRedirect($index);
    $this->assertDatabaseHas('x_api_machines', ['device_no' => 'owned', 'status' => 'disabled']);
    $this->assertDatabaseHas('x_api_machines', ['device_no' => 'other', 'status' => 'active']);
    $this->assertDatabaseHas('x_change_machine_sales', ['order_no' => 'order-owned', 'status' => 'awaiting_payment']);
});
