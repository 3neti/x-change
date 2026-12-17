<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Commercial;

use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Contracts\CommercialComponentEconomicsResolverContract;
use LBHurtado\XChange\Contracts\CommercialLegalTraceResolverContract;
use LBHurtado\XChange\Contracts\CommercialOfferingResolverContract;
use LBHurtado\XChange\Contracts\CommercialOperatorAuthorityContract;
use LBHurtado\XChange\Enums\CommercialActivationAuthority;
use LBHurtado\XChange\Enums\CommercialOfferingOrigin;
use LBHurtado\XChange\Enums\CommercialOfferingStatus;
use LBHurtado\XChange\Enums\CommercialOperatorCapability;
use LBHurtado\XChange\Models\CommercialComponentEconomicsHead;
use LBHurtado\XChange\Models\CommercialOffering;
use LBHurtado\XChange\Models\CommercialOfferingActivation;
use LBHurtado\XChange\Models\CommercialOperatorAuthorization;
use LBHurtado\XChange\Services\Campaigns\CollectionShirtClaim;
use LBHurtado\XCommerce\Data\CommercialCatalogData;
use LBHurtado\XCommerce\Data\CommercialCatalogItemData;
use LBHurtado\XCommerce\Data\CommercialComponentEconomicsData;
use LBHurtado\XCommerce\Data\CommercialComponentEconomicsSetData;
use LBHurtado\XCommerce\Data\CommercialLegalTraceData;
use LBHurtado\XCommerce\Data\CommercialOfferingData;
use LBHurtado\XCommerce\Enums\CommercialAllocationDestinationKind;

final readonly class CommissionDocumentPricing
{
    public function __construct(
        private CommercialOperatorAuthorityContract $authority,
        private CommercialLegalTraceResolverContract $legalTrace,
        private BootstrapCommercialComponentEconomicsFactory $bootstrapEconomics,
        private CommercialOfferingManifestCompiler $offeringManifests,
        private CommercialComponentEconomicsManifestCompiler $economicsManifests,
        private ActivateCommercialOffering $activateOffering,
        private PersistCommercialComponentEconomicsManifest $persistEconomics,
        private ActivateCommercialComponentEconomics $activateEconomics,
        private CommercialGovernanceJournal $journal,
        private CommercialOfferingResolverContract $offeringResolver,
        private CommercialComponentEconomicsResolverContract $economicsResolver,
        private PayCodeCommercialQuoteService $quotes,
    ) {}

    public function execute(Model $operator, string $authorizationReference): CommercialOfferingActivation
    {
        return $this->commission($operator, $authorizationReference, CommercialOperatorCapability::CommissionDocumentPricing, [
            'inputs.fields.documents' => 200,
        ]);
    }

    public function executeShirtClaim(Model $operator, string $authorizationReference, string $designationReference): CommercialOfferingActivation
    {
        return $this->commission($operator, $authorizationReference, CommercialOperatorCapability::CommissionCampaignShirtPricing, CollectionShirtClaim::TARIFFS, trim($designationReference));
    }

    /** @param array<string, int> $prices */
    private function commission(Model $operator, string $authorizationReference, CommercialOperatorCapability $capability, array $prices, ?string $designationReference = null): CommercialOfferingActivation
    {
        $authorizationReference = trim($authorizationReference);
        $authorized = CommercialOperatorAuthorization::query()
            ->where('operator_type', $operator->getMorphClass())
            ->where('operator_id', $operator->getKey())
            ->where('capability', $capability->value)
            ->where('authorization_reference', $authorizationReference)
            ->currentlyValid()->exists();
        if ($authorizationReference === '' || ! $authorized
            || ! $this->authority->allows($operator, $capability)) {
            throw new \DomainException('A designated operator and authorization reference are required.');
        }

        return DB::transaction(function () use ($operator, $authorizationReference, $prices, $capability, $designationReference): CommercialOfferingActivation {
            $head = CommercialComponentEconomicsHead::query()->with('currentActivation.economics')
                ->whereKey('pay_code')->lockForUpdate()->firstOrFail();
            $active = CommercialOfferingActivation::query()->where('profile', 'pay_code')->whereNull('deactivated_at')
                ->lockForUpdate()->firstOrFail();
            if ($active->authority === CommercialActivationAuthority::SingleOperator
                && $active->activation_reference === $authorizationReference) {
                return $active;
            }
            $previous = $active->offering()->firstOrFail();
            $original = $this->offeringResolver->resolve('pay_code');
            $documentPricing = $capability === CommercialOperatorCapability::CommissionDocumentPricing;
            if (collect($original->catalog->items)->contains(fn ($item): bool => array_key_exists($item->reference, $prices))) {
                throw new \DomainException($documentPricing
                    ? 'The active offering already contains document pricing.'
                    : 'The active offering already contains shirt claim pricing.');
            }
            $current = $head->currentActivation?->economics;
            if ($current === null || $current->commercial_offering_id !== $previous->getKey()) {
                throw new \DomainException('Active accounting does not match the current offering.');
            }
            $currentSet = $this->economicsResolver->resolve('pay_code');
            if ($original->catalog->currency !== 'PHP' || $currentSet->currency !== 'PHP') {
                throw new \DomainException($documentPricing ? 'The document fee requires a PHP offering.' : 'Shirt claim fees require a PHP offering.');
            }
            $configuredItems = (array) config('x-commerce.catalogs.pay_code.items', []);
            $newItems = [];
            foreach ($prices as $key => $price) {
                $item = CommercialCatalogItemData::fromArray(
                    $documentPricing ? (array) ($configuredItems[$key] ?? []) : [
                        'unit_price_minor' => $price,
                        'label' => ucfirst(str($key)->afterLast('.')->toString()),
                        'category' => 'input_fields',
                        'expected_provider_cost_basis' => 'local:capture-and-persistence',
                    ],
                    $key,
                    'PHP',
                );
                if ($item->unitPriceMinor !== $price || $item->deprecated) {
                    throw new \DomainException($documentPricing
                        ? 'The commissioned document fee must be the approved PHP 2.00.'
                        : 'The commissioned shirt claim fees must be the approved PHP 0.30 each.');
                }
                $newItems[] = $item;
            }
            $catalogVersion = max($original->catalog->version, (int) config('x-commerce.catalogs.pay_code.version', 0)) + 1;
            $catalog = new CommercialCatalogData(
                $original->catalog->reference, $catalogVersion, $original->catalog->currency,
                [...$original->catalog->items, ...$newItems],
            );
            $candidate = new CommercialOfferingData(
                $original->reference, $original->version, $catalog, $original->waterfallPolicy,
                $original->attributionPolicy, $original->legalTrace, now()->toIso8601String(),
            );
            $designations = filled($designationReference) ? array_fill_keys(array_keys($prices), $designationReference) : [];
            $bootstrap = collect($this->bootstrapEconomics->make('pay_code', $candidate, $designations)->components);
            $baseEconomics = collect($currentSet->components)->firstWhere('componentReference', 'cash.amount');
            $bootstrapBase = $bootstrap->firstWhere('componentReference', 'cash.amount');
            if (! $baseEconomics instanceof CommercialComponentEconomicsData
                || ! $bootstrapBase instanceof CommercialComponentEconomicsData
                || $baseEconomics->toArray() !== $bootstrapBase->toArray()) {
                throw new \DomainException('Existing component economics differ from the configured commissioning policy.');
            }
            $newEconomics = $bootstrap
                ->filter(fn (CommercialComponentEconomicsData $component): bool => array_key_exists($component->componentReference, $prices))
                ->values()
                ->all();
            if (count($newEconomics) !== count($prices)) {
                throw new \DomainException($documentPricing
                    ? 'Document component economics could not be prepared.'
                    : 'Shirt claim component economics could not be prepared.');
            }
            if (! $documentPricing && blank($designationReference)
                && collect($newEconomics)->contains(fn (CommercialComponentEconomicsData $component): bool => collect($component->allocationSchedule?->rules)
                    ->contains(fn ($rule): bool => $rule->destinationKind === CommercialAllocationDestinationKind::ExternalRecipient))) {
                throw new \DomainException('External shirt tariff allocations require an approved recipient designation.');
            }
            $economics = new CommercialComponentEconomicsSetData(
                $currentSet->reference, $currentSet->version + 1, $catalog->reference, $catalog->version, $catalog->currency,
                [...$currentSet->components, ...$newEconomics],
            );
            $version = (int) CommercialOffering::query()->where('reference', $original->reference)->max('version') + 1;
            $priorTrace = $original->legalTrace;
            $trace = new CommercialLegalTraceData(
                jurisdiction: $priorTrace->jurisdiction,
                legalEntityReference: $priorTrace->legalEntityReference,
                profile: $priorTrace->profile,
                profileVersion: $priorTrace->profileVersion,
                decision: $priorTrace->decision,
                decisionReferences: $priorTrace->decisionReferences,
                invariantReferences: array_values(array_diff($priorTrace->invariantReferences, ['x-legal:invariant:maker-checker-publication'])),
                traceReferences: [...$priorTrace->traceReferences, 'prior-offering:'.$previous->snapshot_hash, 'single-operator:'.$authorizationReference],
            );
            $offering = $this->legalTrace->forPublication(new CommercialOfferingData(
                $original->reference, $version, $catalog, $original->waterfallPolicy, $original->attributionPolicy,
                $trace, now()->toIso8601String(),
            ));
            $manifest = $this->offeringManifests->compile('pay_code', $offering);
            $record = CommercialOffering::query()->create([
                'reference' => $offering->reference, 'version' => $offering->version, 'profile' => 'pay_code',
                'status' => CommercialOfferingStatus::Published, 'origin' => CommercialOfferingOrigin::SingleOperator,
                'currency' => $catalog->currency, 'snapshot_hash' => $offering->snapshotHash(), 'snapshot' => $offering->toArray(),
                'manifest_schema' => $manifest->schema, 'manifest_hash' => $manifest->hash, 'manifest_yaml' => $manifest->yaml,
                'source_package' => '3neti/x-change', 'source_package_version' => InstalledVersions::getPrettyVersion('3neti/x-change') ?? 'dev-source',
                'created_by_type' => $operator->getMorphClass(), 'created_by_id' => $operator->getKey(),
                'authorization_reference' => $authorizationReference, 'effective_at' => $offering->effectiveAt,
            ]);
            $this->journal->recordOffering($record, 'commercial.offering.single_operator_authorized', $operator, $authorizationReference);
            $economicsManifest = $this->economicsManifests->compile('pay_code', $offering, $manifest->hash, $economics);
            $activation = $this->activateOffering->execute($record, CommercialActivationAuthority::SingleOperator, $authorizationReference);
            $saved = $this->persistEconomics->execute(
                $record, $economicsManifest, $current->reference, $current->version + 1,
                CommercialOfferingOrigin::SingleOperator, CommercialActivationAuthority::SingleOperator,
            );
            $this->activateEconomics->execute($saved, CommercialActivationAuthority::SingleOperator,
                ($documentPricing ? 'document-economics:' : 'campaign-shirt-economics:').$economicsManifest->hash, actor: $operator, authorizationReference: $authorizationReference);

            if (! $documentPricing) {
                $sample = ['shirt_claim' => CollectionShirtClaim::choices('Blue', 'XL', 'Blue', 'XL')];
                CollectionShirtClaim::quote(CollectionShirtClaim::instructions('PHP', '09170000000', $sample), $this->quotes);
                CollectionShirtClaim::quote(CollectionShirtClaim::instructions('PHP', null, $sample), $this->quotes);
            }

            return $activation;
        }, attempts: 5);
    }
}
