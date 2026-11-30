<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\PayCode;

use Bavix\Wallet\Interfaces\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\PayCodeIssuanceContract;
use LBHurtado\XChange\Contracts\ProviderFundingPolicyContract;
use LBHurtado\XChange\Contracts\ProviderReadinessGuardContract;
use LBHurtado\XChange\Contracts\ProviderRuntimeSettingsResolverContract;
use LBHurtado\XChange\Contracts\RiderSplashArtworkSnapshotterContract;
use LBHurtado\XChange\Contracts\UserResolverContract;
use LBHurtado\XChange\Contracts\WalletAccessContract;
use LBHurtado\XChange\Contracts\XChangeOnboardingGatewayContract;
use LBHurtado\XChange\Data\DebitData;
use LBHurtado\XChange\Data\FundingDecisionData;
use LBHurtado\XChange\Data\IssuerData;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Data\PayCodeLinksData;
use LBHurtado\XChange\Data\PricingEstimateData;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Exceptions\PayCodeIssuerNotResolved;
use LBHurtado\XChange\Exceptions\ProviderProvisioningRequired;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Services\Accounts\AccountLifecycle;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\Banking\VoucherBankSourceSnapshot;
use LBHurtado\XChange\Services\BuildProvisioningFlowDescriptor;
use LBHurtado\XChange\Services\Claim\ClaimEvidenceRequirements;
use LBHurtado\XChange\Services\Commercial\CommercialBillingPolicy;
use LBHurtado\XChange\Services\Commercial\CommercialCustomerChargingGuard;
use LBHurtado\XChange\Services\Commercial\CommercialPricingAcceptanceGuard;
use LBHurtado\XChange\Services\Commercial\PayCodeCommercialSaleService;
use LBHurtado\XChange\Services\Configuration\InstructionCapabilityIssuanceGuard;
use LBHurtado\XChange\Services\Execution\ExecutionEventSubscriptionGuard;
use LBHurtado\XChange\Services\Funding\PreparePayCodeAccountFundingIssuance;
use LBHurtado\XChange\Services\InstructionRevenueAllocatorService;
use LBHurtado\XChange\Services\PayCodeIssuanceTransaction;
use LBHurtado\XChange\Services\Reserve\RequireReserveBackedIssuance;
use LBHurtado\XChange\Services\ResumeProviderProvisioningFromOnboarding;
use LBHurtado\XChange\Services\Treasury\PreparePayCodeTreasuryIssuance;
use LBHurtado\XChange\Services\Treasury\TreasuryCompatibilityLedgerSynchronizer;
use LBHurtado\XChange\Services\VoucherIssuancePayloadNormalizer;
use RuntimeException;

class GeneratePayCode
{
    private ?PayCodeIssuanceFundingOrder $continuationOrder = null;

    public function __construct(
        protected UserResolverContract $users,
        protected WalletAccessContract $wallets,
        protected EstimatePayCodeCost $estimatePayCodeCost,
        protected PayCodeIssuanceContract $issuance,
        protected InstructionRevenueAllocatorService $allocator,
        protected ?ProviderReadinessGuardContract $readinessGuard = null,
        protected ?ProviderRuntimeSettingsResolverContract $settings = null,
        protected ?BuildProvisioningFlowDescriptor $descriptors = null,
        protected ?XChangeOnboardingGatewayContract $onboarding = null,
        protected ?ResumeProviderProvisioningFromOnboarding $onboardingProvisioning = null,
        protected ?ProviderFundingPolicyContract $funding = null,
        protected ?PayCodeCommercialSaleService $commercialSales = null,
        protected ?PreparePayCodeAccountFundingIssuance $accountFunding = null,
        protected ?RiderSplashArtworkSnapshotterContract $splashArtwork = null,
        protected ?TreasuryCompatibilityLedgerSynchronizer $compatibilityLedger = null,
        protected ?PreparePayCodeTreasuryIssuance $treasuryIssuance = null,
        protected ?CommercialPricingAcceptanceGuard $pricingAcceptance = null,
        protected ?CommercialCustomerChargingGuard $customerCharging = null,
        protected ?CommercialBillingPolicy $billingPolicy = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handleFunded(array $input, PayCodeIssuanceFundingOrder $order): GeneratePayCodeResultData
    {
        $previous = $this->continuationOrder;
        $this->continuationOrder = $order;

        try {
            return $this->handle($input);
        } finally {
            $this->continuationOrder = $previous;
        }
    }

    public function handle(array $input): GeneratePayCodeResultData
    {
        $input = app(VoucherIssuancePayloadNormalizer::class)->normalize($input);
        app(InstructionCapabilityIssuanceGuard::class)->ensureAvailable($input);
        $input = app(ClaimEvidenceRequirements::class)->snapshot($input);

        $issuer = $this->resolveOnDemandIssuer($input)
            ?? $this->users->resolve($input);

        if (! $issuer) {
            $issuerId = data_get($input, 'metadata.issuer_id');

            if (! $issuer && $issuerId) {
                $issuerModel = config(
                    'x-change.onboarding.issuer_model',
                    config('auth.providers.users.model')
                );

                if (is_string($issuerModel) && class_exists($issuerModel)) {
                    $issuer = $issuerModel::query()->find($issuerId);
                }
            }
        }

        if (! $issuer) {
            throw new PayCodeIssuerNotResolved('Unable to resolve Pay Code issuer.');
        }

        $input = app(ExecutionEventSubscriptionGuard::class)->prepare($input, $issuer);

        if (! app(AccountLifecycle::class)->isActive($issuer)) {
            $continuationOrder = $this->continuationOrder;
            $fundedContinuation = $continuationOrder !== null
                && $continuationOrder->exists
                && $continuationOrder->issuer_type === $issuer::class
                && (string) $continuationOrder->issuer_id === (string) $issuer->getKey()
                && $continuationOrder->funded_at !== null
                && $continuationOrder->status === PayCodeIssuanceFundingOrderStatus::Issuing
                && PayCodeIssuanceFundingOrder::query()
                    ->whereKey($continuationOrder->getKey())
                    ->where('issuer_type', $issuer::class)
                    ->where('issuer_id', (string) $issuer->getKey())
                    ->where('status', PayCodeIssuanceFundingOrderStatus::Issuing->value)
                    ->whereNotNull('funded_at')
                    ->exists();
            abort_unless($fundedContinuation, 403, 'The account is suspended.');
        }

        if ($this->shouldGuardProviderReadiness()) {
            $provider = $this->settings()->provider(data_get($input, 'provider'));
            $readiness = $this->readinessGuard()->evaluateIssuer($issuer, $provider);
            $resumedProvisioning = $this->resumeProvisioningFromOnboarding($issuer, $input, $provider, $readiness);

            if ($resumedProvisioning !== null && (bool) data_get($resumedProvisioning, 'ready') === true) {
                $readiness = $this->readinessGuard()->evaluateIssuer($issuer, $provider);
            }

            if (! $readiness->ready) {
                throw new ProviderProvisioningRequired(
                    'Pay Code issuance requires provider provisioning before the voucher can be created.',
                    $this->buildProvisioningContext(
                        purpose: 'issue_pay_code',
                        provider: $provider,
                        mode: $readiness->mode,
                        readiness: $readiness->toArray(),
                        onboarding: data_get($resumedProvisioning, 'onboarding')
                            ?? $this->startIssuerOnboarding($issuer, $input, $provider, $readiness->mode),
                    ),
                );
            }
        }

        $input = $this->splashArtwork()->prepare($input);
        $wallet = $this->resolveIssuanceWallet($issuer, $input);
        $input = $this->withAuthoritativeCollectionWallet($input, $wallet);
        $estimate = $this->estimatePayCodeCost->handle($input);
        if (isset($input['fee_bearer']) && (! ($this->billingPolicy ??= app(CommercialBillingPolicy::class))->isBillable()
            || ! config('x-change.commercial.enabled', true))) {
            throw new RuntimeException('Explicit fee bearers require billable commercial pricing.');
        }
        $this->assertAcceptedPricing($input, $estimate);
        ($this->customerCharging ??= app(CommercialCustomerChargingGuard::class))
            ->ensureAuthorized($estimate->customer_charge_minor);
        $funding = $this->fundingPolicy()->assertCanIssue(
            owner: $issuer,
            localWallet: $wallet,
            amount: $this->requiredIssuanceAmount($input, $estimate),
            context: [
                'provider' => data_get($input, 'provider'),
                'funded_order' => $this->continuationOrder,
                'currency' => $estimate->currency,
                'cash_amount' => data_get($input, 'cash.amount'),
                'lifecycle_funding_boundary' => data_get(
                    $input,
                    '_meta.lifecycle_funding_boundary',
                ),
            ],
        );

        app(RequireReserveBackedIssuance::class)
            ->assertOrdinaryIssuanceAllowed($input, $funding);

        if (isset($input['fee_bearer']) && ! $this->shouldAllocateLocalRevenue($funding->authority)) {
            throw new RuntimeException('Explicit fee bearers require Treasury commercial posting.');
        }

        $createdFiles = [];
        $cleanupFiles = static function () use (&$createdFiles): void {
            foreach ($createdFiles as $file) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
            $createdFiles = [];
        };
        try {
            return app(PayCodeIssuanceTransaction::class)->run(function () use ($issuer, $wallet, $input, $estimate, $funding, &$createdFiles, $cleanupFiles): GeneratePayCodeResultData {
                if (! app(AccountLifecycle::class)->lockAndIsActive($issuer)) {
                    $order = $this->continuationOrder;
                    $allowed = $order !== null && PayCodeIssuanceFundingOrder::query()
                        ->whereKey($order->getKey())
                        ->where('issuer_type', $issuer::class)
                        ->where('issuer_id', (string) $issuer->getKey())
                        ->where('status', PayCodeIssuanceFundingOrderStatus::Issuing->value)
                        ->whereNotNull('funded_at')->exists();
                    abort_unless($allowed, 403, 'The account is suspended.');
                }
                $cleanupFiles();
                $this->synchronizeCompatibilityLedger($issuer, $wallet, $funding);
                $balanceBefore = $this->wallets->getBalance($wallet);
                $issuanceInput = $input;
                if (! empty($issuanceInput['issuer_invoice_draft']) || ! empty($issuanceInput['issuer_invoice_drafts'])) {
                    $issuanceInput['_meta']['register_issuance_file'] = static function (array $file) use (&$createdFiles): void {
                        $createdFiles[] = $file;
                    };
                }
                $effectiveProvider = data_get($funding->meta, 'provider');
                if (is_string($effectiveProvider) && $effectiveProvider !== '') {
                    $issuanceInput['provider'] = $effectiveProvider;
                }
                $issued = $this->issuance->issue($issuer, $issuanceInput);
                $selectedBankLink = data_get($funding->meta, 'assigned_bank_account_link_id');
                if ($selectedBankLink !== null) {
                    $voucher = Voucher::query()->findOrFail($issued['voucher_id']);
                    app(VoucherBankSourceSnapshot::class)
                        ->freeze($voucher, (int) $selectedBankLink, requireTreasury: true);
                }
                $allocation = $this->shouldAllocateLocalRevenue($funding->authority)
                    ? $this->allocateCommercialRevenue($issuer, $input, $issued, $estimate, $funding)
                    : $this->providerWalletAllocationPlaceholder($funding);
                $this->reserveTreasuryPrincipal(
                    issuer: $issuer,
                    input: $input,
                    issued: $issued,
                    funding: $funding,
                );
                $this->prepareAccountFunding(
                    issuer: $issuer,
                    input: $input,
                    issued: $issued,
                    allocation: $allocation,
                    funding: $funding,
                );
                $this->reconcileCompatibilityLedger($issuer, $wallet, $funding);

                $balanceAfter = $this->wallets->getBalance($wallet);

                return new GeneratePayCodeResultData(
                    voucher_id: $issued['voucher_id'],
                    code: (string) $issued['code'],
                    amount: $issued['amount'],
                    currency: (string) $issued['currency'],
                    issuer: new IssuerData(
                        id: is_object($issuer) ? ($issuer->id ?? null) : data_get($issuer, 'id'),
                    ),
                    cost: $estimate,
                    wallet: [
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceAfter,
                    ],
                    debit: $this->normalizeDebit($allocation['debit'] ?? null),
                    links: new PayCodeLinksData(
                        redeem: (string) data_get($issued, 'links.redeem'),
                        redeem_path: (string) data_get($issued, 'links.redeem_path'),
                        pay: data_get($issued, 'links.pay'),
                        pay_path: data_get($issued, 'links.pay_path'),
                    ),
                    allocations: $allocation['allocations'] ?? [],
                    stamp_provider: data_get($issued, 'metadata.instructions.metadata.custom.stamp_provider'),
                    stamp_presentation: data_get($issued, 'metadata.instructions.metadata.custom.stamp_presentation'),
                );
            });
        } catch (\Throwable $exception) {
            $cleanupFiles();
            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveOnDemandIssuer(array $input): ?Model
    {
        $reference = data_get($input, '_meta.on_demand_funding_order');

        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        $order = PayCodeIssuanceFundingOrder::query()
            ->where('reference', trim($reference))
            ->first();

        if (! $order instanceof PayCodeIssuanceFundingOrder
            || ! class_exists($order->issuer_type)
            || ! is_a($order->issuer_type, Model::class, true)) {
            return null;
        }

        $issuer = $order->issuer_type::query()->find($order->issuer_id);

        return $issuer instanceof Model ? $issuer : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertAcceptedPricing(array $input, PricingEstimateData $estimate): void
    {
        $decision = data_get($input, 'pricing');
        if (data_get($input, 'execution.schema') === 'voucher.execution.v2' && is_array($decision)) {
            ($this->pricingAcceptance ??= app(CommercialPricingAcceptanceGuard::class))->assertV2Decision($decision, $estimate);
        }
        $expected = data_get($input, '_pricing');

        if (! is_array($expected)) {
            return;
        }

        ($this->pricingAcceptance ??= app(CommercialPricingAcceptanceGuard::class))
            ->assertExpected($expected, $estimate);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveIssuanceWallet(Model $issuer, array $input): mixed
    {
        if (data_get($input, '_meta.lifecycle_funding_boundary') !== 'isolated_compatibility_wallet') {
            return $this->wallets->resolveForUser($issuer);
        }

        if (! app()->environment(
            (array) config('x-change.lifecycle.synthetic_funding_environments', ['local', 'testing'])
        )) {
            return $this->wallets->resolveForUser($issuer);
        }

        if (! method_exists($issuer, 'getWallet') || ! method_exists($issuer, 'createWallet')) {
            return $this->wallets->resolveForUser($issuer);
        }

        return $issuer->getWallet('lifecycle')
            ?? $issuer->createWallet([
                'name' => 'Lifecycle Scenario Funds',
                'slug' => 'lifecycle',
            ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withAuthoritativeCollectionWallet(array $input, mixed $wallet): array
    {
        $requiresCollectionWallet = in_array(
            data_get($input, 'voucher_type'),
            ['payable', 'settlement'],
            true,
        ) || data_get($input, 'metadata.flow_type') === 'collectible';

        if (! $requiresCollectionWallet) {
            return $input;
        }

        data_set(
            $input,
            'metadata.collection_wallet_id',
            (string) $wallet->getKey(),
        );

        return $input;
    }

    protected function splashArtwork(): RiderSplashArtworkSnapshotterContract
    {
        return $this->splashArtwork
            ?? app(RiderSplashArtworkSnapshotterContract::class);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function buildAllocationContext(array $input, array $issued, PricingEstimateData $estimate): array
    {
        return [
            'requested_amount' => data_get($input, 'cash.amount'),
            'requested_currency' => data_get($input, 'cash.currency'),
            'idempotency_key' => data_get($input, '_meta.idempotency_key')
                ?: 'pay-code-issuance:'.data_get($issued, 'code'),
            'correlation_id' => data_get($input, '_meta.correlation_id'),
            'cost' => [
                'currency' => $estimate->currency,
                'base_fee' => $estimate->base_fee,
                'components' => $estimate->components,
                'total' => $estimate->total,
                'charges' => $estimate->charges,
            ],
        ];
    }

    /**
     * @return object&Wallet
     */
    protected function assertWalletableIssuer(mixed $issuer): object
    {
        if (! is_object($issuer) || ! $issuer instanceof Wallet) {
            throw new RuntimeException('Resolved issuer is not wallet-enabled.');
        }

        return $issuer;
    }

    protected function normalizeDebit(mixed $debit): DebitData
    {
        if (is_object($debit)) {
            return new DebitData(
                id: $debit->id ?? null,
                amount: $debit->amount ?? null,
            );
        }

        if (is_array($debit)) {
            return new DebitData(
                id: $debit['id'] ?? null,
                amount: $debit['amount'] ?? null,
            );
        }

        return new DebitData;
    }

    protected function fundingPolicy(): ProviderFundingPolicyContract
    {
        return $this->funding ??= app(ProviderFundingPolicyContract::class);
    }

    protected function shouldAllocateLocalRevenue(string $authority): bool
    {
        return in_array($authority, ['local_ledger', 'manual'], true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $issued
     * @return array<string, mixed>
     */
    protected function allocateCommercialRevenue(
        mixed $issuer,
        array $input,
        array $issued,
        PricingEstimateData $estimate,
        FundingDecisionData $funding,
    ): array {
        if (! ($this->billingPolicy ??= app(CommercialBillingPolicy::class))->isBillable()) {
            return $this->informationalCommercialPlaceholder($estimate);
        }

        if ((bool) config('x-change.commercial.enabled', true)
            && $issuer instanceof Model) {
            $connectionReference = data_get($funding->meta, 'treasury_connection_reference');
            $selectedBankLink = data_get($funding->meta, 'assigned_bank_account_link_id');
            if ($selectedBankLink !== null) {
                $voucher = Voucher::query()->findOrFail($issued['voucher_id']);
                $frozen = app(VoucherBankSourceSnapshot::class)->forVoucher($voucher);
                $connection = app(AssignedBankTreasuryConnection::class)
                    ->resolve($issuer, (int) $selectedBankLink);
                if (! is_array($frozen) || ($frozen['account_link_id'] ?? null) !== (int) $selectedBankLink
                    || ($frozen['treasury_connection_reference'] ?? null) !== $connection->reference
                    || ($frozen['treasury_inventory_reference'] ?? null) !== $connection->inventoryReference
                    || ($frozen['treasury_resource_reference'] ?? null) !== $connection->settlementResourceReference) {
                    throw new RuntimeException('The Pay Code Treasury connection does not match the selected bank account.');
                }
                $connectionReference = $connection->reference;
            }

            return $this->commercialSales()->post(
                issuer: $issuer,
                input: $input,
                issued: $issued,
                provider: (string) data_get(
                    $funding->meta,
                    'provider',
                    data_get($input, 'provider', 'manual'),
                ),
                acceptedEstimate: $estimate,
                connectionReference: $connectionReference,
            );
        }

        return $this->allocator->allocate(
            issuer: $this->assertWalletableIssuer($issuer),
            estimate: $estimate,
            context: $this->buildAllocationContext($input, $issued, $estimate),
        );
    }

    /**
     * @return array{total_minor:int,total:float,currency:string,allocations:array<int, mixed>,debit:array{id:null,amount:string},billing_mode:string,estimated_total_minor:int}
     */
    protected function informationalCommercialPlaceholder(PricingEstimateData $estimate): array
    {
        return [
            'total_minor' => 0,
            'total' => 0.0,
            'currency' => $estimate->currency,
            'allocations' => [],
            'debit' => [
                'id' => null,
                'amount' => '0',
            ],
            'billing_mode' => 'informational',
            'estimated_total_minor' => (int) round($estimate->total * 100),
        ];
    }

    protected function commercialSales(): PayCodeCommercialSaleService
    {
        return $this->commercialSales ??= app(PayCodeCommercialSaleService::class);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $issued
     * @param  array<string, mixed>  $allocation
     */
    protected function prepareAccountFunding(
        mixed $issuer,
        array $input,
        array $issued,
        array $allocation,
        FundingDecisionData $funding,
    ): void {
        if (
            ! $issuer instanceof Model
        ) {
            return;
        }

        $this->accountFunding()->handle(
            issuer: $issuer,
            input: $input,
            issued: $issued,
            commercial: $allocation,
            provider: (string) data_get(
                $funding->meta,
                'provider',
                data_get($input, 'provider', 'manual'),
            ),
        );
    }

    protected function accountFunding(): PreparePayCodeAccountFundingIssuance
    {
        return $this->accountFunding ??= app(
            PreparePayCodeAccountFundingIssuance::class,
        );
    }

    protected function synchronizeCompatibilityLedger(
        mixed $issuer,
        mixed $wallet,
        FundingDecisionData $funding,
    ): void {
        if (! $issuer instanceof Model) {
            return;
        }

        ($this->compatibilityLedger ??= app(
            TreasuryCompatibilityLedgerSynchronizer::class,
        ))->synchronize($issuer, $wallet, $funding);
    }

    protected function reconcileCompatibilityLedger(
        mixed $issuer,
        mixed $wallet,
        FundingDecisionData $funding,
    ): void {
        if (! $issuer instanceof Model) {
            return;
        }

        ($this->compatibilityLedger ??= app(
            TreasuryCompatibilityLedgerSynchronizer::class,
        ))->reconcileAfterIssuance($issuer, $wallet, $funding);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $issued
     */
    protected function reserveTreasuryPrincipal(
        mixed $issuer,
        array $input,
        array $issued,
        FundingDecisionData $funding,
    ): void {
        if (! $issuer instanceof Model) {
            return;
        }

        ($this->treasuryIssuance ??= app(
            PreparePayCodeTreasuryIssuance::class,
        ))->handle($issuer, $input, $issued, $funding);
    }

    protected function requiredIssuanceAmount(array $input, PricingEstimateData $estimate): float
    {
        return $estimate->account_debit
            ?? (float) data_get($input, 'cash.amount', 0) + $estimate->total;
    }

    /**
     * @return array{total_minor:int,total:float,currency:string,allocations:array<int, array<string, mixed>>,debit:array{id:null,amount:string}}
     */
    protected function providerWalletAllocationPlaceholder(FundingDecisionData $funding): array
    {
        return [
            'total_minor' => $funding->required_minor,
            'total' => $funding->required_minor / 100,
            'currency' => $funding->currency,
            'allocations' => [],
            'debit' => [
                'id' => null,
                'amount' => '0',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    protected function resumeProvisioningFromOnboarding(
        mixed $issuer,
        array $input,
        string $provider,
        mixed $readiness,
    ): ?array {
        return $this->onboardingProvisioning()->handle(
            $this->onboardingReference($input),
            $issuer,
            [
                'provider' => $provider,
                'mode' => $readiness->mode,
                'purpose' => 'IssuePayCode',
                'status' => 'ready',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function startIssuerOnboarding(
        mixed $issuer,
        array $input,
        string $provider,
        ?string $mode,
    ): array {
        return (array) $this->onboarding()->startIssuer([
            'provider' => $provider,
            'mode' => $mode,
            'mobile' => is_object($issuer) ? ($issuer->mobile ?? null) : data_get($input, 'mobile'),
            'email' => is_object($issuer) ? ($issuer->email ?? null) : data_get($input, 'email'),
            'name' => is_object($issuer) ? ($issuer->name ?? null) : data_get($input, 'name'),
            'metadata' => [
                'issuer_id' => is_object($issuer) ? ($issuer->id ?? null) : data_get($input, 'metadata.issuer_id'),
                'onboarding_reference' => $this->onboardingReference($input),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $readiness
     * @param  array<string, mixed>  $onboarding
     * @return array<string, mixed>
     */
    protected function buildProvisioningContext(
        string $purpose,
        string $provider,
        ?string $mode,
        array $readiness,
        array $onboarding,
    ): array {
        $descriptor = $this->descriptors()->handle(
            $provider,
            $mode ?? 'wallet_create',
            data_get($readiness, 'topology'),
        );

        return [
            'purpose' => $purpose,
            'provider' => $provider,
            'mode' => $mode,
            'reason' => data_get($readiness, 'reason'),
            'missing' => data_get($readiness, 'missing', []),
            'readiness' => $readiness,
            'onboarding' => $onboarding,
            'descriptor' => $descriptor->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function onboardingReference(array $input): ?string
    {
        $reference = data_get($input, 'onboarding.reference')
            ?? data_get($input, 'metadata.onboarding_reference')
            ?? data_get($input, '_meta.onboarding_reference');

        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        return trim($reference);
    }

    protected function readinessGuard(): ProviderReadinessGuardContract
    {
        return $this->readinessGuard ??= app(ProviderReadinessGuardContract::class);
    }

    protected function settings(): ProviderRuntimeSettingsResolverContract
    {
        return $this->settings ??= app(ProviderRuntimeSettingsResolverContract::class);
    }

    protected function descriptors(): BuildProvisioningFlowDescriptor
    {
        return $this->descriptors ??= app(BuildProvisioningFlowDescriptor::class);
    }

    protected function onboarding(): XChangeOnboardingGatewayContract
    {
        return $this->onboarding ??= app(XChangeOnboardingGatewayContract::class);
    }

    protected function onboardingProvisioning(): ResumeProviderProvisioningFromOnboarding
    {
        return $this->onboardingProvisioning ??= app(ResumeProviderProvisioningFromOnboarding::class);
    }

    protected function shouldGuardProviderReadiness(): bool
    {
        if ($this->readinessGuard !== null || $this->settings !== null) {
            return true;
        }

        return app()->bound(ProviderReadinessGuardContract::class)
            && app()->bound(ProviderRuntimeSettingsResolverContract::class);
    }
}
