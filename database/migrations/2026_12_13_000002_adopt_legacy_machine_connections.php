<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LBHurtado\XApi\Registry\MachineConnections;

return new class extends Migration
{
    public function up(): void
    {
        $profile = config('jetinno.connection');
        $environment = config('jetinno.environment');
        if (! Schema::hasTable('x_api_machine_connections') || ! is_string($profile) || $profile === ''
            || ! in_array($environment, ['test', 'sandbox', 'production'], true)
            || config('x-api.connections.'.$profile.'.driver') !== 'jetinno') {
            return;
        }

        $connections = app(MachineConnections::class);
        DB::table('x_change_partner_api_clients')
            ->where('environment', $environment === 'production' ? 'production' : 'sandbox')
            ->select(['id', 'issuer_type', 'issuer_id', 'name'])
            ->chunkById(100, function ($clients) use ($connections, $environment, $profile): void {
                foreach ($clients as $client) {
                    $connections->adoptLegacyDevices($client->issuer_type, (string) $client->issuer_id, (string) $client->id, 'jetinno', $environment, $profile, $client->name);
                }
            });
    }

    public function down(): void {}
};
