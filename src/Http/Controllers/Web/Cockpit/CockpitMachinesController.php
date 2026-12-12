<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LBHurtado\XApi\Contracts\ManageDeviceRegistry;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;

final readonly class CockpitMachinesController
{
    public function __construct(private ManageDeviceRegistry $devices) {}

    public function index(Request $request): Response
    {
        $clients = $this->clients($request);
        $devices = $this->devices->forClients(array_map('strval', array_keys($clients)));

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
            'devices' => array_map(function (array $device) use ($sales, $clients, $requests): array {
                $key = $this->key($device['client_id'], $device['environment'], $device['device_id']);
                $sale = $sales->get($key);
                $latest = $requests->get($key);

                return [
                    'id' => $device['id'],
                    'device_id' => $device['device_id'],
                    'environment' => $device['environment'],
                    'name' => $device['name'],
                    'enabled' => $device['enabled'],
                    'connection' => $clients[$device['client_id']],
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
            'store_url' => route('x-change.cockpit.machines.store'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'connection_device_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        $clientIds = array_map('strval', array_keys($this->clients($request, activeOnly: true)));

        if (! $this->devices->addFromConnection($clientIds, (int) $input['connection_device_id'], $input['device_id'], $input['name'] ?? $input['device_id'])) {
            throw ValidationException::withMessages(['device_id' => 'The device ID is in use or the selected connection is unavailable.']);
        }

        return to_route('x-change.cockpit.machines.index');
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
