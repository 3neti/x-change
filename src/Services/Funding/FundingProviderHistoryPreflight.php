<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Carbon\CarbonImmutable;
use LBHurtado\EmiCore\Contracts\ProviderFundingHistoryRequestFactory;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingHistoryRequestData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\EmiCore\Exceptions\ProviderFundingVerificationIndeterminate;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;

final readonly class FundingProviderHistoryPreflight
{
    public function __construct(
        private FundingProviderAdapterRegistry $providers,
        private TreasuryProviderConnectionCatalog $connections,
    ) {}

    /** @param list<string> $connectionReferences */
    public function run(array $connectionReferences = []): array
    {
        $results = [];
        $now = CarbonImmutable::now();

        foreach ($this->connections->active($connectionReferences) as $connection) {
            $result = [
                'reference' => $connection->reference,
                'provider' => $connection->provider,
                'ready' => false,
                'classification' => null,
            ];

            try {
                $adapter = $this->providers->for($connection->provider);
                if (! $adapter instanceof ProviderFundingHistoryRequestFactory) {
                    $result['classification'] = 'invalid_response';
                    $results[] = $result;

                    continue;
                }

                $request = $adapter->createFundingHistoryRequest(new ProviderFundingHistoryRequestData(
                    provider: $connection->provider,
                    reference: 'provider-preflight:'.$connection->reference,
                    connectionReference: $connection->reference,
                    expectedAmountMinor: 1,
                    currency: $connection->currency,
                    observedAfter: $now->subMinutes(15)->toDateTimeImmutable(),
                    observedBefore: $now->toDateTimeImmutable(),
                ));
                if ($request === null) {
                    $result['classification'] = 'invalid_response';
                    $results[] = $result;

                    continue;
                }

                try {
                    $adapter->verifyFunding($request);
                } catch (ProviderFundingNotObserved) {
                    // A healthy history endpoint with no matching payment is still ready.
                }
                $result['ready'] = true;
            } catch (ProviderFundingVerificationIndeterminate) {
                $result['classification'] = 'matching_failure';
            } catch (\Throwable $exception) {
                $result['classification'] = FundingInstructionFailureDetails::from($exception)->classification;
            }

            $results[] = $result;
        }

        return $results;
    }
}
