<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryOpeningCutoverContract;
use LBHurtado\XChange\Services\Treasury\ApplyProductionTreasuryCutover;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class ApplyProductionTreasuryCutoverCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:apply-production
        {manifest : Local approved production cutover YAML}
        {--approve= : SHA-256 of the exact parsed manifest}';

    protected $description = 'Checksum a reviewed Payout manifest or execute the approved 0019 and 0068 opening cutover';

    public function handle(): int
    {
        try {
            $path = (string) $this->argument('manifest');
            if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new DomainException('Provide a readable local cutover manifest.');
            }
            $manifest = Yaml::parseFile($path);
            if (! is_array($manifest)) {
                throw new DomainException('Provide a structured cutover manifest.');
            }
            $approved = $this->option('approve');
            if ($approved === null) {
                $result = [
                    'status' => 'manifest_checksum_only',
                    'sha256' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
                ];
            } else {
                if (! app()->bound(TreasuryOpeningCutoverContract::class)) {
                    throw new DomainException('The Wallet release with audited cutover support is required.');
                }
                $result = app(ApplyProductionTreasuryCutover::class)->run($manifest, (string) $approved);
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('The cutover failed and no cutover transaction was committed.');
        }

        return self::FAILURE;
    }
}
