<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Claim;

use Illuminate\Console\Command;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\RiderStampArtworkArtifactStoreContract;

final class MaterializeStampArtworkCommand extends Command
{
    protected $signature = 'x-change:claim:materialize-stamp-artwork
        {code : Existing Pay Code}
        {--force : Replace an existing valid artwork artifact}
        {--json : Emit a machine-readable result}';

    protected $description = 'Materialize immutable static Stamp artwork for an existing Pay Code';

    public function handle(RiderStampArtworkArtifactStoreContract $artifacts): int
    {
        $code = strtoupper(trim((string) $this->argument('code')));
        $voucher = Voucher::query()->where('code', $code)->first();

        if (! $voucher instanceof Voucher) {
            return $this->renderResult([
                'schema' => 'x-change.rider-stamp-artwork-command.v1',
                'success' => false,
                'status' => 'not_found',
                'pay_code' => $code,
            ], self::FAILURE);
        }

        $artifact = $artifacts->materialize($voucher, (bool) $this->option('force'));

        if ($artifact === null) {
            return $this->renderResult([
                'schema' => 'x-change.rider-stamp-artwork-command.v1',
                'success' => false,
                'status' => 'unavailable',
                'pay_code' => $code,
                'money_changed' => false,
            ], self::FAILURE);
        }

        return $this->renderResult([
            'schema' => 'x-change.rider-stamp-artwork-command.v1',
            'success' => true,
            'status' => 'ready',
            'pay_code' => $code,
            'artifact' => $artifact->toArray(),
            'money_changed' => false,
        ], self::SUCCESS);
    }

    /** @param array<string, mixed> $payload */
    private function renderResult(array $payload, int $exitCode): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $exitCode;
        }

        if ($payload['success']) {
            $this->info('Immutable Stamp artwork is ready.');
        } else {
            $this->error('Immutable Stamp artwork is unavailable.');
        }

        $this->line('Pay Code: '.($payload['pay_code'] ?? '—'));
        $this->line('Status: '.($payload['status'] ?? 'unknown'));

        return $exitCode;
    }
}
