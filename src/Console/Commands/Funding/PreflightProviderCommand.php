<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Funding;

use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Funding\FundingProviderHistoryPreflight;
use Throwable;

final class PreflightProviderCommand extends Command
{
    protected $signature = 'x-change:funding:provider-preflight
        {--connection=* : Limit the check to explicit connection references}
        {--json : Emit a machine-readable result}';

    protected $description = 'Check provider transaction-history access without moving money';

    public function handle(FundingProviderHistoryPreflight $preflight): int
    {
        try {
            $results = $preflight->run(array_values((array) $this->option('connection')));
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(['ready' => collect($results)->every(fn (array $result): bool => $result['ready']), 'connections' => $results], JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Connection', 'Provider', 'Status', 'Classification'], array_map(
                static fn (array $result): array => [$result['reference'], $result['provider'], $result['ready'] ? 'ready' : 'unavailable', $result['classification'] ?? ''],
                $results,
            ));
        }

        return collect($results)->every(fn (array $result): bool => $result['ready']) ? self::SUCCESS : self::FAILURE;
    }
}
