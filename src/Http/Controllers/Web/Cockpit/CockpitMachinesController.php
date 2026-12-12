<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use LBHurtado\XApi\Contracts\ManageDeviceRegistry;
use LBHurtado\XApi\Registry\MachineConnections;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PartnerApiOperatorCapability;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Services\MachineSale\MachineDisplayPolicyResolver;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiOperatorAuthority;

final readonly class CockpitMachinesController
{
    public function __construct(private ManageDeviceRegistry $devices) {}

    public function index(Request $request): Response
    {
        $owner = $this->owner($request);
        $connections = app(MachineConnections::class)->forOwner($owner->getMorphClass(), (string) $owner->getKey())->keyBy('id');
        $clients = $this->clients($request);
        $activeClients = $this->eligibleClients($request);
        $devices = $this->devices->forClients(array_map('strval', array_keys($clients)));

        $registered = $connections->isEmpty() ? collect() : DB::table('x_api_machines')
            ->whereIn('connection_id', $connections->keys())
            ->pluck('connection_id', 'id');

        $sales = MachineSale::query()->whereIn('partner_api_client_id', array_keys($clients))
            ->whereIn('device_no', array_column($devices, 'device_id'))
            ->select(['id', 'partner_api_client_id', 'environment', 'device_no', 'order_no', 'status', 'created_at'])
            ->whereIn('id', MachineSale::query()
                ->whereIn('partner_api_client_id', array_keys($clients))
                ->whereIn('device_no', array_column($devices, 'device_id'))
                ->selectRaw('MAX(id)')
                ->groupBy('partner_api_client_id', 'environment', 'device_no'))
            ->get()->keyBy(fn (MachineSale $sale): string => $this->key((string) $sale->partner_api_client_id, $sale->environment, $sale->device_no));

        $requests = DB::table('x_change_machine_request_statuses')
            ->whereIn('partner_api_client_id', array_keys($clients))
            ->whereIn('device_id', array_column($devices, 'device_id'))
            ->get()->keyBy(fn (object $row): string => $this->key((string) $row->partner_api_client_id, $row->environment, $row->device_id));

        return Inertia::render('x-change/cockpit/Machines', [
            'devices' => array_map(function (array $device) use ($sales, $clients, $requests, $registered, $connections): array {
                $key = $this->key($device['client_id'], $device['environment'], $device['device_id']);
                $sale = $sales->get($key);
                $latest = $requests->get($key);

                return [
                    'id' => $device['id'],
                    'device_id' => $device['device_id'],
                    'environment' => $device['environment'],
                    'name' => $device['name'],
                    'enabled' => $device['enabled'],
                    'connection_id' => $registered->get($device['id']),
                    'connection' => $connections->get($registered->get($device['id']))->name ?? $clients[$device['client_id']],
                    'disable_url' => route('x-change.cockpit.machines.disable', $device['id']),
                    'last_request' => $latest !== null ? [
                        'at' => CarbonImmutable::parse($latest->received_at)->toIso8601String(),
                        'order_reference' => $latest->order_reference,
                        'status' => $latest->outcome === 'generated' ? 'QR generated' : 'Request rejected',
                    ] : ($sale === null ? null : [
                        'at' => $sale->created_at->toIso8601String(),
                        'order_reference' => $sale->order_no,
                        'status' => match ($sale->status) {
                            MachineSaleStatus::Preparing => 'Preparing QR',
                            MachineSaleStatus::ReviewRequired => 'Needs review',
                            default => 'QR generated',
                        },
                    ]),
                ];
            }, $devices),
            'connections' => $connections->map(fn (object $connection): array => [
                'id' => (int) $connection->id,
                'name' => $connection->name,
                'provider' => $connection->provider,
                'environment' => $connection->environment,
                'ready' => $this->ready($connection, $activeClients),
                'commission_url' => $connection->partner_client_id === null && $this->canCommission($owner, $connection->environment)
                    ? route('x-change.cockpit.machines.connections.commission', $connection->id)
                    : null,
            ])->values()->all(),
            'eligible_clients' => $activeClients->filter(fn (PartnerApiClient $client): bool => $this->canCommission(
                $owner,
                $client->environment === 'production' ? 'production' : 'test',
            ))->map(fn (PartnerApiClient $client): array => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
                'environment' => $client->environment,
            ])->values()->all(),
            'connection_store_url' => route('x-change.cockpit.machines.connections.store'),
            'store_url' => route('x-change.cockpit.machines.store'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'connection_id' => ['required_without:connection_device_id', 'prohibits:connection_device_id', 'nullable', 'integer', 'min:1'],
            'connection_device_id' => ['required_without:connection_id', 'nullable', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        if (isset($input['connection_id'])) {
            $owner = $this->owner($request);
            $registry = app(MachineConnections::class);
            $connection = $registry->forOwner($owner->getMorphClass(), (string) $owner->getKey())
                ->firstWhere('id', (int) $input['connection_id']);

            if ($connection === null || ! $this->ready($connection, $this->eligibleClients($request))) {
                throw ValidationException::withMessages(['connection_id' => 'Select a ready connection.']);
            }

            if (! $registry->addDevice($owner->getMorphClass(), (string) $owner->getKey(), (int) $connection->id, $connection->partner_client_id, $connection->profile, $input['device_id'], $input['name'] ?? $input['device_id'])) {
                throw ValidationException::withMessages(['device_id' => 'The device ID is in use or the selected connection is unavailable.']);
            }

            return to_route('x-change.cockpit.machines.index');
        }

        $clientIds = array_map('strval', array_keys($this->clients($request, activeOnly: true)));
        if (DB::table('x_api_machines')
            ->where('id', (int) $input['connection_device_id'])->whereNotNull('connection_id')->exists()) {
            throw ValidationException::withMessages(['connection_id' => 'Select the registered connection to add a device.']);
        }

        if (! $this->devices->addFromConnection($clientIds, (int) $input['connection_device_id'], $input['device_id'], $input['name'] ?? $input['device_id'])) {
            throw ValidationException::withMessages(['device_id' => 'The device ID is in use or the selected connection is unavailable.']);
        }

        return to_route('x-change.cockpit.machines.index');
    }

    public function storeConnection(Request $request, MachineConnections $connections): RedirectResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'in:jetinno'],
            'environment' => ['required', 'in:test,production'],
        ]);

        $environment = $input['environment'] === 'test' && config('jetinno.environment') === 'sandbox'
            ? 'sandbox'
            : $input['environment'];
        $connections->create($owner->getMorphClass(), (string) $owner->getKey(), $input['name'], $input['provider'], $environment);

        return to_route('x-change.cockpit.machines.index');
    }

    public function commissionConnection(Request $request, int $connection, MachineConnections $connections): RedirectResponse
    {
        $owner = $this->owner($request);
        $record = $connections->forOwner($owner->getMorphClass(), (string) $owner->getKey())->firstWhere('id', $connection);
        abort_if($record === null, 404);
        abort_unless($this->canCommission($owner, $record->environment), 403);

        $input = $request->validate([
            'client_id' => ['required', 'integer', 'min:1'],
            'merchant_number' => ['required', 'string', 'max:100'],
        ]);
        $client = $this->eligibleClients($request)->get((string) $input['client_id']);
        $profile = $this->configuredProfile($record->provider, $record->environment);
        $merchant = DB::table('x_api_merchants')->where('merchant_number', $input['merchant_number'])->first(['id']);
        if ($client === null || $client->environment !== $this->clientEnvironment($record->environment) || $profile === null || $merchant === null) {
            throw ValidationException::withMessages(['client_id' => 'Select an active client for this environment, enter a registered merchant number, and finish the provider configuration.']);
        }

        if (! $connections->commission($owner->getMorphClass(), (string) $owner->getKey(), $connection, (string) $client->getKey(), (int) $merchant->id, $profile)) {
            throw ValidationException::withMessages(['client_id' => 'This connection has already been commissioned.']);
        }

        return to_route('x-change.cockpit.machines.index');
    }

    private function owner(Request $request): Model
    {
        $owner = $request->user();
        abort_unless($owner instanceof Model, 403);

        return $owner;
    }

    private function canCommission(Model $owner, string $environment): bool
    {
        return app(PartnerApiOperatorAuthority::class)->allows($owner, $environment === 'production'
            ? PartnerApiOperatorCapability::ActivateProductionClients
            : PartnerApiOperatorCapability::ManageSandboxClients);
    }

    private function eligibleClients(Request $request): Collection
    {
        return PartnerApiClient::query()->whereKey(array_keys($this->clients($request, activeOnly: true)))
            ->get()->filter(fn (PartnerApiClient $client): bool => $this->machineClientReady($client))
            ->keyBy(fn (PartnerApiClient $client): string => (string) $client->getKey());
    }

    private function machineClientReady(PartnerApiClient $client): bool
    {
        if (! $client->isActive() || ! in_array('pay-codes:issue', $client->scopes ?? [], true)) {
            return false;
        }

        try {
            $policy = app(MachineDisplayPolicyResolver::class)->resolve($client);
        } catch (InvalidArgumentException) {
            return false;
        }

        $limit = (int) config('jetinno.max_qr_content_length', 128);

        return $limit >= 1 && $limit <= 175 && $policy->maximumContentLength <= $limit;
    }

    private function clientEnvironment(string $environment): string
    {
        return $environment === 'production' ? 'production' : 'sandbox';
    }

    private function ready(object $connection, Collection $clients): bool
    {
        $client = $clients->get($connection->partner_client_id);
        $profile = $this->configuredProfile($connection->provider, $connection->environment);

        return $client !== null && $client->environment === $this->clientEnvironment($connection->environment)
            && $connection->merchant_id !== null && $profile !== null && $connection->profile === $profile;
    }

    private function configuredProfile(string $provider, string $environment): ?string
    {
        $profile = config('jetinno.connection');
        if ($provider !== 'jetinno' || ! config('jetinno.enabled') || ! is_string($profile) || $profile === ''
            || ! in_array(config('jetinno.environment'), $environment === 'test' ? ['test', 'sandbox'] : ['production'], true)) {
            return null;
        }

        $settings = config('x-api.connections.'.$profile);
        if (! is_array($settings) || ($settings['enabled'] ?? false) !== true || ($settings['driver'] ?? null) !== $provider
            || ! filled(config('jetinno.username')) || ! filled(config('jetinno.api_key')) || empty(config('jetinno.allowed_notify_hosts'))
            || ! filled($settings['username'] ?? null) || ! filled($settings['api_key'] ?? null)
            || array_diff((array) config('jetinno.allowed_notify_hosts'), (array) ($settings['allowed_notify_hosts'] ?? [])) !== []) {
            return null;
        }

        return $profile;
    }

    public function disable(Request $request, int $device): RedirectResponse
    {
        $clientIds = array_map('strval', array_keys($this->clients($request)));
        abort_unless($this->devices->disable($clientIds, $device), 404);

        return to_route('x-change.cockpit.machines.index');
    }

    private function clients(Request $request, bool $activeOnly = false): array
    {
        $owner = $request->user();
        abort_unless($owner instanceof Model, 403);

        return PartnerApiClient::query()
            ->where('issuer_type', $owner->getMorphClass())
            ->where('issuer_id', (string) $owner->getKey())
            ->when($activeOnly, fn ($query) => $query->where('status', 'active'))
            ->pluck('name', 'id')->all();
    }

    private function key(string $client, string $environment, string $device): string
    {
        return json_encode([$client, $environment, $device], JSON_THROW_ON_ERROR);
    }
}
