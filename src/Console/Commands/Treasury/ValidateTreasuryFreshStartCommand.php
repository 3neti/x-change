<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Treasury\TreasuryFreshStartPreview;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class ValidateTreasuryFreshStartCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:validate
        {path : Local YAML manifest}
        {--fresh-start-preview : Calculate proposed starting balances without posting}';

    protected $description = 'Validate a fresh-start preview against current Treasury and NetBank balances';

    public function handle(): int
    {
        if (! $this->option('fresh-start-preview')) {
            $this->components->error('Specify --fresh-start-preview.');

            return self::FAILURE;
        }

        try {
            $path = (string) $this->argument('path');
            if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                throw new DomainException('Provide a readable local YAML manifest.');
            }

            $result = app(TreasuryFreshStartPreview::class)->validate(Yaml::parseFile($path));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return $result['bank_reads_verified'] && collect($result['accounts'])->every('target_available')
                ? self::SUCCESS : self::FAILURE;
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());
        } catch (Throwable) {
            $this->components->error('The fresh-start preview could not be validated.');
        }

        return self::FAILURE;
    }
}
