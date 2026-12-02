<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use LBHurtado\XJournal\Data\ExecutionActorData;
use LBHurtado\XJournal\Data\ExecutionJournalEntryData;
use LBHurtado\XJournal\Data\ExecutionReferenceData;
use LBHurtado\XJournal\Data\ExecutionSubjectData;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;
use Throwable;

final readonly class FundingProviderDiagnosticJournal
{
    public function __construct(private ExecutionJournalRecorder $recorder) {}

    /** @param array<string, mixed> $diagnostics */
    public function record(
        string $event,
        string $requestReference,
        ?string $orderReference,
        ?string $intentReference,
        array $diagnostics,
    ): bool {
        $key = 'funding-provider-diagnostic:'.$requestReference.':'.$event.':'.sha1((string) json_encode($diagnostics));

        try {
            if (ExecutionJournalEntry::query()->where('idempotency_key', $key)->exists()) {
                return true;
            }

            $this->recorder->record(new ExecutionJournalEntryData(
                eventType: 'funding.provider_'.$event,
                occurredAt: CarbonImmutable::now(),
                actor: new ExecutionActorData(id: $requestReference, type: 'system'),
                subject: new ExecutionSubjectData(id: $requestReference, type: 'funding_request'),
                references: new ExecutionReferenceData(
                    correlationId: $orderReference ?? $requestReference,
                    externalReference: $intentReference,
                ),
                idempotencyKey: $key,
                payload: [
                    'request_reference' => $requestReference,
                    'order_reference' => $orderReference,
                    'intent_reference' => $intentReference,
                    ...array_intersect_key($diagnostics, array_flip([
                        'operation', 'http_status', 'classification', 'retryable', 'last_successful_provider_check',
                    ])),
                ],
                metadata: ['schema' => 'x-change.funding-provider-diagnostic.v1'],
            ));

            return true;
        } catch (Throwable $exception) {
            Log::warning('Funding provider diagnostic could not be recorded', [
                'request_reference' => $requestReference,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }
}
