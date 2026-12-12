<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LBHurtado\XApi\XApiServiceProvider;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Enums\PartnerApiOperatorCapability;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PartnerApiOperatorAuthorization;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiOperatorAuthority;

function installCockpitMachineRegistry(): void
{
    app()->register(XApiServiceProvider::class);
    foreach ([
        'x_api_machines' => '2026_12_08_000001_create_x_api_registry_tables.php',
        'x_api_machine_connections' => '2026_12_13_000001_create_x_api_machine_connections.php',
    ] as $table => $file) {
        if (! Schema::hasTable($table)) {
            $migration = require InstalledVersions::getInstallPath('3neti/x-api').'/database/migrations/'.$file;
            $migration->up();
        }
    }
}

it('scopes device listing, replacement and disabling to the owning account', function (): void {
    installCockpitMachineRegistry();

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

    config(['jetinno.connection' => 'fixture', 'jetinno.environment' => 'test', 'x-api.connections.fixture.driver' => 'jetinno']);
    $migration = require __DIR__.'/../../../database/migrations/2026_12_13_000002_adopt_legacy_machine_connections.php';
    $migration->up();
    $migration->up();

    $this->assertDatabaseCount('x_api_machine_connections', 2);
    $this->get($index)->assertOk()
        ->assertJsonCount(1, 'props.connections')
        ->assertJsonPath('props.devices.0.device_id', 'owned')
        ->assertJsonPath('props.devices.0.last_request.order_reference', 'order-owned');

});

it('requires commissioning and account ownership before registering the first device', function (): void {
    installCockpitMachineRegistry();
    $this->withoutMiddleware(ThrottleRequests::class);

    config([
        'jetinno.enabled' => true,
        'jetinno.connection' => 'jetinno',
        'jetinno.environment' => 'test',
        'jetinno.username' => 'fixture',
        'jetinno.api_key' => 'fixture-key',
        'jetinno.allowed_notify_hosts' => ['example.com'],
        'x-api.connections.jetinno' => [
            'enabled' => true, 'driver' => 'jetinno', 'username' => 'fixture',
            'api_key' => 'fixture-key', 'allowed_notify_hosts' => ['example.com'],
        ],
    ]);
    $owner = actingAsTestUser();
    $other = actingAsTestUser();
    $this->actingAs($owner);
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(),
        'oauth_client_id' => 'first-device-fixture',
        'name' => 'Coffee API',
        'issuer_type' => $owner->getMorphClass(),
        'issuer_id' => (string) $owner->getKey(),
        'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'],
        'mandate' => ['machine_display_channel' => 'jetinno-jl500'],
        'activated_at' => now(),
    ]);
    DB::table('x_api_merchants')->insert(['merchant_number' => 'coffee', 'name' => 'Coffee']);
    $index = route('x-change.cockpit.machines.index');
    $store = route('x-change.cockpit.machines.store');
    $this->post(route('x-change.cockpit.machines.connections.store'), [
        'name' => 'Coffee', 'provider' => 'jetinno', 'environment' => 'test',
    ])->assertRedirect($index);
    $connection = DB::table('x_api_machine_connections')->where('name', 'Coffee')->value('id');
    $commission = route('x-change.cockpit.machines.connections.commission', $connection);
    $this->post($store, ['connection_id' => $connection, 'device_id' => '51142'])->assertSessionHasErrors('connection_id');
    $this->post($commission, ['client_id' => $client->id, 'merchant_number' => 'coffee'])->assertForbidden();
    $this->actingAs($other)->post($commission, ['client_id' => $client->id, 'merchant_number' => 'coffee'])->assertNotFound();

    $this->actingAs($owner);
    PartnerApiOperatorAuthorization::query()->create([
        'operator_type' => $owner->getMorphClass(),
        'operator_id' => $owner->getKey(),
        'capability' => PartnerApiOperatorCapability::ManageSandboxClients->value,
        'authorization_reference' => 'machine-test-operator',
        'valid_from' => now()->subMinute(),
    ]);
    $this->app->forgetInstance(PartnerApiOperatorAuthority::class);
    $this->post($commission, ['client_id' => $client->id, 'merchant_number' => 'coffee'])->assertRedirect($index);
    $this->post($store, ['connection_id' => $connection, 'device_id' => '51142'])->assertRedirect($index);
    $this->post($store, ['connection_id' => $connection, 'device_id' => '51142'])->assertSessionHasErrors('device_id');
    $this->actingAs($other)->post($store, ['connection_id' => $connection, 'device_id' => 'forbidden'])->assertSessionHasErrors('connection_id');
    $this->assertDatabaseHas('x_api_machines', ['connection_id' => $connection, 'device_no' => '51142', 'status' => 'active']);
});
