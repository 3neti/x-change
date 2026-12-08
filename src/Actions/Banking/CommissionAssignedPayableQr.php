<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Banking;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Models\BankAccountAssignment;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\Banking\BankAccountAdministrationAccess;
use LBHurtado\XChange\Services\Banking\NetbankAccountAssignmentPreflight;
use LBHurtado\XJournal\Data\ExecutionActorData;
use LBHurtado\XJournal\Data\ExecutionJournalEntryData;
use LBHurtado\XJournal\Data\ExecutionReferenceData;
use LBHurtado\XJournal\Data\ExecutionSubjectData;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;
use RuntimeException;

final readonly class CommissionAssignedPayableQr
{
    public function __construct(
        private BankAccountAdministrationAccess $access,
        private AssignedBankTreasuryConnection $connections,
        private NetbankAccountAssignmentPreflight $preflight,
        private AuditLoggerContract $audit,
        private ExecutionJournalRecorder $journal,
    ) {}

    public function handle(BankAccountAssignment $assignment, Model $actor, bool $monitoringConfirmed): void
    {
        if (! $actor instanceof Authenticatable || ! $this->access->canConfigure($actor)) {
            throw ValidationException::withMessages(['account' => 'Account configuration authority is required.']);
        }
        if (! $monitoringConfirmed || ! config('x-change.payment.attempts.assigned_netbank_payables_enabled')
            || ! config('x-change.funding.dedicated_netbank_direct_qr_enabled')) {
            throw ValidationException::withMessages(['account' => 'Payable QR monitoring and feature switches must be ready.']);
        }

        DB::transaction(function () use ($assignment, $actor): void {
            $locked = BankAccountAssignment::query()->lockForUpdate()->findOrFail($assignment->getKey());
            $owner = $locked->owner;
            $details = $locked->details_ciphertext;
            $number = data_get($details, 'account_number');
            $alias = data_get($details, 'vca_alias');
            $link = $locked->providerAccountLink()->lockForUpdate()->first();
            $routing = $link?->routing_profile_ciphertext;
            if (! $owner instanceof Model || $locked->provider !== 'netbank' || ! is_string($number)
                || ! is_string($alias) || ! preg_match('/\A[0-9]{5}\z/', $alias)
                || $link === null || $link->owner_type !== $owner->getMorphClass()
                || (string) $link->owner_id !== (string) $owner->getKey() || $link->provider !== 'netbank'
                || $link->disabled_at !== null || ! $link->isReady()
                || ! in_array('funding', $link->capabilities ?? [], true)
                || preg_replace('/\D+/', '', (string) data_get($routing, 'bank_account_number')) !== $number
                || data_get($routing, 'vca_alias') !== $alias) {
                throw ValidationException::withMessages(['account' => 'The assigned funding account is not ready.']);
            }
            if (! $this->preflight->inspect()['ready']) {
                throw ValidationException::withMessages(['account' => 'Account records need reconciliation.']);
            }
            $this->preflight->assertAliasAssignable($alias, $number);
            try {
                $connection = $this->connections->resolve($owner, (int) $link->getKey());
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['account' => 'A separate Treasury connection is required.']);
            }
            $metadata = is_array($link->metadata) ? $link->metadata : [];
            if (data_get($metadata, 'funding_assignment.historical_references_reviewed') !== true
                && data_get($metadata, 'funding_assignment.scope') !== 'fresh_intents_only') {
                throw ValidationException::withMessages(['account' => 'Funding address commissioning is required.']);
            }
            if (data_get($metadata, 'payable_qr_assignment.instruction_mode') === 'direct_qr') {
                return;
            }
            $metadata['payable_qr_assignment'] = [
                'instruction_mode' => 'direct_qr',
                'actor_type' => $actor->getMorphClass(),
                'actor_id' => (string) $actor->getKey(),
                'checked_at' => now()->toIso8601String(),
                'monitoring_confirmed' => true,
            ];
            $link->forceFill(['metadata' => $metadata])->save();
            $this->journal->record(new ExecutionJournalEntryData(
                eventType: 'bank_account.payable_qr.commissioned',
                occurredAt: CarbonImmutable::now(),
                actor: new ExecutionActorData(id: (string) $actor->getKey(), type: $actor->getMorphClass()),
                subject: new ExecutionSubjectData(id: (string) $locked->getKey(), type: 'bank_account_assignment', display: 'Dedicated payable QR'),
                references: new ExecutionReferenceData(correlationId: 'bank-account:'.$locked->getKey(), causationId: 'payable_qr_commissioned', executionId: (string) $locked->getKey(), externalReference: null),
                idempotencyKey: 'x-change:payable-qr-commission:'.$locked->getKey(),
                payload: ['provider' => 'netbank', 'treasury_connection' => $connection->reference, 'instruction_mode' => 'direct_qr'],
                metadata: ['schema' => 'x-change.payable-qr-commission.v1', 'canonical_audit_source' => 'x-journal'],
            ));
            $this->audit->log('funding.assigned_account.payable_qr_commissioned', [
                'account_assignment_id' => $locked->getKey(),
                'actor_type' => $actor->getMorphClass(),
                'actor_id' => (string) $actor->getKey(),
                'treasury_connection' => $connection->reference,
            ]);
        }, attempts: 3);
    }
}
