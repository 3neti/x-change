<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Treasury\TreasuryBaseline;
use Throwable;

final class VerifyTreasuryBaselineCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:verify {path : Local baseline file to verify}';

    protected $description = 'Verify a Treasury baseline offline and report integrity and bank coverage separately';

    public function handle(TreasuryBaseline $baseline): int
    {
        try {
            $path = (string) $this->argument('path');
            if (str_contains($path, '://') || ! is_file($path)) {
                throw new DomainException('Use a local baseline file.');
            }

            $artifact = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $snapshot = $artifact['snapshot'] ?? null;
            if (! is_array($snapshot) || ! is_string($artifact['sha256'] ?? null)
                || ! hash_equals($artifact['sha256'], hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)))) {
                throw new DomainException('The baseline checksum does not match.');
            }

            $report = $baseline->verify($snapshot);
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));

            return $report['snapshot_integrity'] ? self::SUCCESS : self::FAILURE;
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());
        } catch (Throwable) {
            $this->components->error('The baseline file could not be verified.');
        }

        return self::FAILURE;
    }
}
