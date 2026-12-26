<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\XChange\Services\Treasury\TreasuryBaseline;
use LBHurtado\XChange\Services\Treasury\TreasuryBaselineManifest;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use Throwable;

final class CaptureTreasuryBaselineCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:capture {path : New local file for the private baseline}
        {--manifest= : Local YAML baseline manifest (required)}';

    protected $description = 'Capture the configured NetBank balance and Treasury obligations without posting money';

    public function handle(TreasuryBaseline $baseline, TreasuryProviderConnectionCatalog $catalog): int
    {
        try {
            $snapshot = $baseline->capture(
                TreasuryBaselineManifest::fromFile((string) $this->option('manifest')),
                $catalog,
                app(NetbankFundingApiClient::class),
            );
            $artifact = json_encode([
                'sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
                'snapshot' => $snapshot,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            $this->writePrivateFile((string) $this->argument('path'), $artifact.PHP_EOL);
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->components->error('The Treasury baseline could not be captured.');

            return self::FAILURE;
        }

        $report = $baseline->verify($snapshot);
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return $report['snapshot_integrity'] ? self::SUCCESS : self::FAILURE;
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        if ($path === '' || str_contains($path, '://')) {
            throw new DomainException('Use a local filesystem path.');
        }

        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }

        if ($file === false) {
            throw new DomainException('Could not create a new baseline file. The path must not exist.');
        }

        try {
            if (fwrite($file, $contents) !== strlen($contents) || ! fflush($file)) {
                throw new DomainException('Could not write the complete baseline file.');
            }
        } catch (Throwable $exception) {
            fclose($file);
            unlink($path);

            throw $exception;
        }

        fclose($file);
    }
}
