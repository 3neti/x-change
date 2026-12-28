<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Treasury\TreasuryFreshStartApply;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class ApplyTreasuryFreshStartCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:apply
        {path : Local YAML manifest}
        {--return= : Frozen GQCC return reference}
        {--evidence= : Approval and no-submission evidence reference}
        {--fee-no-submission-evidence= : Evidence that the dated fee attempt stopped before bank submission}
        {--execute-fixture : Apply the full cutover in fixtures}
        {--retire-gqcc-only : Close GQCC and release its exact held principal by internal posting}';

    protected $description = 'Preview the Treasury cutover or apply a supported cutover in fixtures';

    public function handle(): int
    {
        try {
            $path = (string) $this->argument('path');
            if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new DomainException('Provide a readable local YAML manifest.');
            }

            $result = app(TreasuryFreshStartApply::class)->run(
                Yaml::parseFile($path),
                (string) $this->option('return'),
                (string) $this->option('evidence'),
                (bool) $this->option('execute-fixture'),
                $this->option('fee-no-submission-evidence'),
                (bool) $this->option('retire-gqcc-only'),
            );
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return $result['apply'] !== 'blocked'
                ? self::SUCCESS : self::FAILURE;
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());
        } catch (Throwable) {
            $this->components->error('The fresh-start cutover could not be prepared or applied.');
        }

        return self::FAILURE;
    }
}
