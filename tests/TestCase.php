<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Tests;

use Bavix\Wallet\WalletServiceProvider as BavixWalletServiceProvider;
use FrittenKeeZ\Vouchers\VouchersServiceProvider;
use Illuminate\Cookie\CookieServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Session\SessionServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Laravel\Passport\PassportServiceProvider;
use LBHurtado\Cash\CashServiceProvider;
use LBHurtado\Contact\ContactServiceProvider;
use LBHurtado\EmiCore\Contracts\PayoutProvider;
use LBHurtado\EmiCore\EmiCoreServiceProvider;
use LBHurtado\EmiPaynamicsConstellation\Adapters\ConstellationFundingProviderAdapter;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationCustomerProvisioner;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationDeferredApprovalScope;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationPayoutApprovalReplayPolicy;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationPendingPayoutOtpInterpreter;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationProvisioningGateway;
use LBHurtado\EmiPaynamicsConstellation\Support\ConstellationWalletProjectionSynchronizer;
use LBHurtado\FormFlowManager\Services\DriverService as FormFlowDriverService;
use LBHurtado\Instruction\Database\Seeders\InstructionItemSeeder;
use LBHurtado\Instruction\InstructionServiceProvider;
use LBHurtado\Merchant\MerchantServiceProvider;
use LBHurtado\ModelChannel\ModelChannelServiceProvider;
use LBHurtado\ModelInput\ModelInputServiceProvider;
use LBHurtado\Onboarding\OnboardingServiceProvider;
use LBHurtado\PaymentGateway\Funding\NetbankFundingProviderAdapter;
use LBHurtado\PaymentGateway\Funding\NetbankReusableFundingAddressProvider;
use LBHurtado\PaymentGateway\Support\NetbankPayerMobileInterpreter;
use LBHurtado\PaymentGateway\Support\NetbankProvisioningGatewayFactory;
use LBHurtado\PaymentGateway\Support\NetbankProvisioningProfile;
use LBHurtado\PaymentGateway\Support\NetbankSettlementRailConfiguration;
use LBHurtado\PaymentGateway\Support\NetbankSourceAccountReadiness;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Voucher\VoucherServiceProvider;
use LBHurtado\Wallet\WalletServiceProvider as LBHurtadoWalletServiceProvider;
use LBHurtado\XAffiliation\XAffiliationServiceProvider;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Providers\XChangeServiceProvider;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressProviderRegistry;
use LBHurtado\XChange\Tests\Fakes\FakeAuditLogger;
use LBHurtado\XChange\Tests\Fakes\FakePayoutProvider;
use LBHurtado\XChange\Tests\Fakes\User;
use LBHurtado\XCockpit\CockpitServiceProvider;
use LBHurtado\XCockpitDefault\DefaultCockpitThemeServiceProvider;
use LBHurtado\XCommerce\XCommerceServiceProvider;
use LBHurtado\XProvisioning\XProvisioningServiceProvider;
use LBHurtado\XRay\XRayServiceProvider;
use LBHurtado\XRider\XRiderServiceProvider;
use Mews\Purifier\PurifierServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use ReflectionClass;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelData\Normalizers\ArrayableNormalizer;
use Spatie\LaravelData\Normalizers\ArrayNormalizer;
use Spatie\LaravelData\Normalizers\JsonNormalizer;
use Spatie\LaravelData\Normalizers\ModelNormalizer;
use Spatie\LaravelData\Normalizers\ObjectNormalizer;
use Spatie\SchemalessAttributes\SchemalessAttributesServiceProvider;
use Symfony\Component\Yaml\Yaml;

abstract class TestCase extends Orchestra
{
    protected FakePayoutProvider $fakePayoutProvider;

    protected FakeAuditLogger $fakeAuditLogger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->singleton(NetbankReusableFundingAddressProvider::class);
        $this->app->tag(NetbankReusableFundingAddressProvider::class, 'emi.standing-funding-address-providers');
        $this->app->forgetInstance(StandingFundingAddressProviderRegistry::class);
        $this->app->singleton(NetbankSourceAccountReadiness::class);
        $this->app->tag(NetbankSourceAccountReadiness::class, 'emi.provider-source-account-readiness');
        $this->app->singleton(NetbankProvisioningProfile::class);
        $this->app->tag(NetbankProvisioningProfile::class, 'emi.provider-provisioning-profiles');
        $this->app->singleton(NetbankProvisioningGatewayFactory::class);
        $this->app->tag(NetbankProvisioningGatewayFactory::class, 'emi.provider-provisioning-gateway-factories');
        $this->app->singleton(NetbankSettlementRailConfiguration::class);
        $this->app->tag(NetbankSettlementRailConfiguration::class, 'emi.provider-settlement-rail-configurations');
        $this->app->singleton(NetbankPayerMobileInterpreter::class);
        $this->app->tag(NetbankPayerMobileInterpreter::class, 'emi.provider-payer-mobile-interpreters');
        $this->app->singleton(NetbankFundingProviderAdapter::class);
        $this->app->tag(NetbankFundingProviderAdapter::class, 'emi.funding-destination-resolvers');
        $this->app->singleton(ConstellationFundingProviderAdapter::class);
        $this->app->tag(ConstellationFundingProviderAdapter::class, 'emi.funding-destination-resolvers');
        $this->app->singleton(ConstellationDeferredApprovalScope::class);
        $this->app->tag(ConstellationDeferredApprovalScope::class, 'emi.deferred-payout-approval-scopes');
        $this->app->singleton(ConstellationCustomerProvisioner::class);
        $this->app->tag(ConstellationCustomerProvisioner::class, 'emi.provider-customer-provisioners');
        $this->app->singleton(ConstellationProvisioningGateway::class);
        $this->app->tag(ConstellationProvisioningGateway::class, 'emi.provider-provisioning-gateways');
        $this->app->singleton(ConstellationWalletProjectionSynchronizer::class);
        $this->app->tag(ConstellationWalletProjectionSynchronizer::class, 'emi.provider-wallet-projection-synchronizers');
        $this->app->singleton(ConstellationPendingPayoutOtpInterpreter::class);
        $this->app->tag(ConstellationPendingPayoutOtpInterpreter::class, 'emi.pending-payout-otp-interpreters');
        $this->app->singleton(ConstellationPayoutApprovalReplayPolicy::class);
        $this->app->tag(ConstellationPayoutApprovalReplayPolicy::class, 'emi.payout-approval-replay-policies');

        $this->app->bind(FormFlowDriverService::class, fn () => new class extends FormFlowDriverService
        {
            public function loadConfig(string $driverName = 'voucher-redemption'): void
            {
                if ($driverName !== 'voucher-redemption') {
                    parent::loadConfig($driverName);

                    return;
                }

                $this->config = Yaml::parseFile(__DIR__.'/../config/form-flow-drivers/voucher-redemption.yaml');
            }
        });

        $this->fakePayoutProvider = new FakePayoutProvider;
        $this->app->instance(PayoutProvider::class, $this->fakePayoutProvider);

        $this->fakeAuditLogger = new FakeAuditLogger;
        $this->app->instance(AuditLoggerContract::class, $this->fakeAuditLogger);

        $this->seedInstructionItems();
    }

    protected function tearDown(): void
    {
        if (getenv('XCHANGE_MYSQL_TEST_DATABASE') || getenv('XCHANGE_PGSQL_TEST_DATABASE')) {
            // Dedicated database fixtures are preserved for inspection; unrelated package rollbacks are not part of this concurrency test.
            $this->cachedTestMigratorProcessors = [];
        }

        parent::tearDown();
    }

    public function fakePayoutProvider(): FakePayoutProvider
    {
        return $this->fakePayoutProvider;
    }

    protected function getPackageProviders($app): array
    {
        return array_values(array_filter([
            LaravelDataServiceProvider::class,
            SchemalessAttributesServiceProvider::class,
            CookieServiceProvider::class,
            SessionServiceProvider::class,
            InertiaServiceProvider::class,
            PassportServiceProvider::class,
            BavixWalletServiceProvider::class,
            CashServiceProvider::class,
            LBHurtadoWalletServiceProvider::class,
            ModelChannelServiceProvider::class,
            ModelInputServiceProvider::class,
            VouchersServiceProvider::class,
            ContactServiceProvider::class,
            VoucherServiceProvider::class,
            InstructionServiceProvider::class,
            EmiCoreServiceProvider::class,
            MerchantServiceProvider::class,
            $this->optionalProvider('LBHurtado\\MoneyIssuer\\MoneyIssuerServiceProvider'),
            $this->optionalProvider('LBHurtado\\XJournal\\XJournalServiceProvider'),
            $this->optionalProvider('LBHurtado\\XAction\\XActionServiceProvider'),
            $this->optionalProvider('LBHurtado\\XFeedback\\XFeedbackServiceProvider'),
            $this->optionalProvider('LBHurtado\\XCampaign\\XCampaignServiceProvider'),
            $this->optionalProvider('LBHurtado\\SettlementEnvelope\\SettlementEnvelopeServiceProvider'),
            $this->optionalProvider('ThreeNeti\\SettlementEnvelopeAui\\SettlementEnvelopeAuiServiceProvider'),
            $this->optionalProvider('ThreeNeti\\SettlementEnvelopePhilhealth\\SettlementEnvelopePhilhealthServiceProvider'),
            $this->optionalProvider('LBHurtado\\FormHandlerDocument\\DocumentHandlerServiceProvider'),
            XCommerceServiceProvider::class,
            XProvisioningServiceProvider::class,
            XAffiliationServiceProvider::class,
            CockpitServiceProvider::class,
            DefaultCockpitThemeServiceProvider::class,
            XChangeServiceProvider::class,
            PurifierServiceProvider::class,
            XRiderServiceProvider::class,
            XRayServiceProvider::class,
        ]));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $app['config']->set('app.locale', 'en');

        $app['config']->set('database.default', 'testing');
        $mysqlDatabase = getenv('XCHANGE_MYSQL_TEST_DATABASE');
        $postgresDatabase = getenv('XCHANGE_PGSQL_TEST_DATABASE');
        if (is_string($postgresDatabase) && $postgresDatabase !== '') {
            if (preg_match('/\Axchange_boundary_test_[a-z0-9_]+\z/', $postgresDatabase) !== 1) {
                throw new \RuntimeException('The PostgreSQL test database name must begin with xchange_boundary_test_.');
            }

            $app['config']->set('database.connections.testing', [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('XCHANGE_PGSQL_TEST_PORT') ?: 5432),
                'database' => $postgresDatabase,
                'username' => getenv('XCHANGE_PGSQL_TEST_USERNAME') ?: 'postgres',
                'password' => getenv('XCHANGE_PGSQL_TEST_PASSWORD') ?: '',
                'charset' => 'utf8',
                'prefix' => '',
                'schema' => 'public',
                'timezone' => 'UTC',
            ]);
        } elseif (is_string($mysqlDatabase) && $mysqlDatabase !== '') {
            if (preg_match('/\Axchange_boundary_test_[a-z0-9_]+\z/', $mysqlDatabase) !== 1) {
                throw new \RuntimeException('The MySQL test database name must begin with xchange_boundary_test_.');
            }

            Builder::defaultStringLength(150);

            $app['config']->set('database.connections.testing', [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('XCHANGE_MYSQL_TEST_PORT') ?: 3306),
                'database' => $mysqlDatabase,
                'username' => getenv('XCHANGE_MYSQL_TEST_USERNAME') ?: 'root',
                'password' => getenv('XCHANGE_MYSQL_TEST_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
            ]);
            $app->bind(Blueprint::class, function ($app, array $parameters) {
                return new class($parameters['connection'], $parameters['table'], $parameters['callback'] ?? null) extends Blueprint
                {
                    protected function createIndexName($type, array $columns)
                    {
                        $name = parent::createIndexName($type, $columns);

                        return strlen($name) <= 64 ? $name : substr($name, 0, 47).'_'.substr(hash('sha256', $name), 0, 16);
                    }
                };
            });
        } else {
            $app['config']->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }

        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.guards.api', [
            'driver' => 'passport',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model' => User::class,
        ]);

        // Force voucher package to use the extended voucher model.
        $app['config']->set('vouchers.models.voucher', Voucher::class);

        // Minimal route required by GenerateVouchers metadata creation.
        Route::get('/redeem', fn () => 'ok')->name('redeem.start');

        $app['config']->set('x-change.routes.web', true);
        $app['config']->set('x-change.routes.api', true);
        $app['config']->set('x-change.routes.legacy_lifecycle_api.enabled', true);
        $app['config']->set('x-change.partner_api.enabled', true);
        $app['config']->set('passport.private_key', 'test-oauth-private-key');
        $app['config']->set('passport.public_key', 'test-oauth-public-key');
        $app['config']->set('x-change.deployment.profile_explicitly_configured', true);
        $app['config']->set('x-change.commissioning.enabled', false);
        $app['config']->set('x-change.affiliation.enabled', false);
        $app['config']->set('x-change.legal.eula.enabled', false);
        $app['config']->set('x-change.onboarding.mobile_first_auth', false);
        $app['config']->set('x-change.instance.id', 'x-change-test-instance');
        $app['config']->set('x-affiliation.identity_pepper', 'x-change-test-affiliation-pepper');

        // The package testbench explicitly provisions safe, non-production
        // capability doubles. Individual readiness tests override these values
        // to exercise fail-closed production and missing-configuration paths.
        $app['config']->set('location-handler.opencage_api_key', 'test-opencage-key');
        $app['config']->set('location-handler.map_provider', 'mapbox');
        $app['config']->set('location-handler.mapbox_token', 'test-mapbox-token');
        $app['config']->set('kyc-handler.use_fake', true);
        $app['config']->set('otp-handler.driver', 'txtcmdr');
        $app['config']->set('otp-handler.txtcmdr.base_url', 'https://txtcmdr.example.test');
        $app['config']->set('otp-handler.txtcmdr.api_token', 'test-txtcmdr-token');

        $app['config']->set('x-change.product.name', 'X-Change');
        $app['config']->set('x-change.product.code', 'x-change');
        $app['config']->set('x-change.product.default_currency', 'PHP');
        $app['config']->set('x-change.product.default_country', 'PH');

        $app['config']->set('x-change.terminology.voucher', 'Pay Code');
        $app['config']->set('x-change.terminology.voucher_code', 'Pay Code');
        $app['config']->set('x-change.terminology.redeem', 'Claim');
        $app['config']->set('x-change.terminology.withdraw', 'Withdraw');
        $app['config']->set('x-change.terminology.wallet', 'Wallet');
        $app['config']->set('x-change.terminology.account', 'Account');

        $app['config']->set('x-change.pricing.currency', 'PHP');
        $app['config']->set('x-change.pricing.base_fee', 0.0);
        $app['config']->set('x-change.pricing.components', [
            'cash' => 0.0,
            'kyc' => 25.0,
            'otp' => 2.0,
            'selfie' => 5.0,
            'signature' => 3.0,
            'location' => 1.0,
            'webhook' => 0.0,
            'email_feedback' => 0.0,
            'sms_feedback' => 0.0,
        ]);
        $app['config']->set('x-change.commercial.enabled', false);
        $app['config']->set('x-change.commercial.billing.mode', 'billable');
        $app['config']->set(
            'x-change.funding.requests.bank_transfer.reserved_amounts.enabled',
            false,
        );

        $app['config']->set('payment-gateway.netbank.funding.corporate_account_number', '113001000019');
        $app['config']->set('payment-gateway.netbank.funding.corporate_account_name', 'X Change Treasury');
        $app['config']->set('payment-gateway.netbank.funding.vca_alias', '91500');
        $app['config']->set('constellation.funding.wallet_id', 'CNSTWLLT000001');

        $app['config']->set('data.validation_strategy', 'always');
        $app['config']->set('data.max_transformation_depth', 6);
        $app['config']->set('data.throw_when_max_transformation_depth_reached', 6);
        $app['config']->set('data.normalizers', [
            ModelNormalizer::class,
            ArrayableNormalizer::class,
            ObjectNormalizer::class,
            ArrayNormalizer::class,
            JsonNormalizer::class,
        ]);
        $app['config']->set('data.date_format', 'Y-m-d\\TH:i:sP');

        config()->set('x-change.onboarding.issuer_model', User::class);

        $app['config']->set('model-channel.rules.mobile', ['string']);
    }

    protected function defineDatabaseMigrations(): void
    {
        if (getenv('XCHANGE_RESET_ISOLATED_TEST_DATABASE') === '1') {
            $database = (string) config('database.connections.testing.database');
            if (! in_array(config('database.connections.testing.driver'), ['mysql', 'pgsql'], true)
                || preg_match('/\Axchange_boundary_test_[a-z0-9_]+\z/', $database) !== 1) {
                throw new \RuntimeException('Only explicitly named isolated boundary test databases may be reset.');
            }
            Schema::connection('testing')->dropAllTables();
        }
        // Laravel default tables, including users. Loaded once only.
        $this->loadLaravelMigrations();

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');

        $passportRoot = dirname((new ReflectionClass(PassportServiceProvider::class))->getFileName(), 2);
        $this->loadMigrationsFrom($passportRoot.'/database/migrations');

        // Lower-level dependencies first.
        $this->runBaseWalletTablesMigrations();
        $this->loadWalletTreasuryMigrations();

        // Base vouchers table from 3neti/laravel-vouchers.
        $this->runBaseVoucherTablesMigration();

        // Cash package migrations.
        $this->loadCashPackageMigrations();

        // Model Channel package migrations.
        $this->loadModelChannelPackageMigrations();

        // Contact package migrations.
        $this->loadContactPackageMigrations();

        // Model-input package migrations.
        $this->loadModelInputPackageMigrations();

        // Higher-level voucher package migrations.
        $this->loadVoucherPackageMigrations();

        // Instruction package migrations.
        $this->loadInstructionPackageMigrations();

        // Onboarding package migrations.
        $this->loadOnboardingPackageMigrations();
        $this->loadProvisioningPackageMigrations();
        $this->loadAffiliationPackageMigrations();

        // Merchant QR profile migrations.
        $this->loadMerchantPackageMigrations();

        // Provider-neutral funding evidence migrations.
        $this->loadEmiCoreFundingMigrations();

        // Optional Settlement OS read-only integration package migrations.
        $this->loadOptionalCockpitIntegrationMigrations();
        $this->loadSettlementEnvelopeMigrations();

        // Extra voucher-support tables used by voucher package tests/flows.
        $this->runVoucherSupportMigrations();

        $packageMigrations = __DIR__.'/../database/migrations';
        if (getenv('XCHANGE_MYSQL_TEST_DATABASE')) {
            $temporaryMigrations = sys_get_temp_dir().'/xchange-mysql-test-migrations-'.getmypid();
            if (! is_dir($temporaryMigrations) && ! mkdir($temporaryMigrations, 0700, true) && ! is_dir($temporaryMigrations)) {
                throw new \RuntimeException('Unable to prepare isolated MySQL test migrations.');
            }

            foreach (glob($packageMigrations.'/*.php') ?: [] as $migration) {
                if (str_contains(basename($migration), 'standing_funding_address_binding_effective_time_corrections')) {
                    continue;
                }
                $target = $temporaryMigrations.'/'.basename($migration);
                if (! file_exists($target) && ! symlink($migration, $target)) {
                    throw new \RuntimeException('Unable to link an isolated MySQL test migration.');
                }
            }
            $packageMigrations = $temporaryMigrations;
        }
        $this->loadMigrationsFrom($packageMigrations);
    }

    protected function loadInstructionPackageMigrations(): void
    {
        $path = $this->packageRoot(InstructionServiceProvider::class).'/database/migrations';

        if (is_dir($path) && (glob($path.'/*.php') ?: []) !== []) {
            $this->loadMigrationsFrom($path);
        }
    }

    protected function loadWalletTreasuryMigrations(): void
    {
        if (Schema::hasTable('treasury_inventories')) {
            return;
        }

        $path = $this->packageRoot(LBHurtadoWalletServiceProvider::class).'/database/migrations';

        foreach (glob($path.'/*_create_treasury_*_table.php') ?: [] as $migration) {
            $this->runMigrationFile($migration);
        }

        foreach (glob($path.'/*_allow_source_only_treasury_position_operations.php') ?: [] as $migration) {
            $this->runMigrationFile($migration);
        }
    }

    protected function loadOnboardingPackageMigrations(): void
    {
        $path = $this->packageRoot(OnboardingServiceProvider::class).'/database/migrations';

        if (is_dir($path) && (glob($path.'/*.php') ?: []) !== []) {
            $this->loadMigrationsFrom($path);
        }
    }

    protected function loadProvisioningPackageMigrations(): void
    {
        $path = $this->packageRoot(XProvisioningServiceProvider::class).'/database/migrations';

        if (is_dir($path) && (glob($path.'/*.php') ?: []) !== []) {
            $this->loadMigrationsFrom($path);
        }
    }

    protected function loadAffiliationPackageMigrations(): void
    {
        $path = $this->packageRoot(XAffiliationServiceProvider::class).'/database/migrations';

        if (is_dir($path) && (glob($path.'/*.php') ?: []) !== []) {
            $this->loadMigrationsFrom($path);
        }
    }

    protected function loadMerchantPackageMigrations(): void
    {
        $path = $this->packageRoot(MerchantServiceProvider::class).'/database/migrations';

        if (is_dir($path) && (glob($path.'/*.php') ?: []) !== []) {
            $this->loadMigrationsFrom($path);
        }
    }

    protected function loadEmiCoreFundingMigrations(): void
    {
        $path = $this->packageRoot(EmiCoreServiceProvider::class).'/database/migrations';

        foreach ([
            '2025_01_01_000008_create_webhook_receipts_table.php',
            '2026_07_23_085518_create_provider_funding_observations_table.php',
            '2026_07_23_085520_harden_emi_webhook_receipts_for_funding_evidence.php',
            '2026_09_23_000001_add_payer_identity_to_provider_funding_observations.php',
        ] as $migration) {
            $this->runMigrationFile($path.'/'.$migration);
        }
    }

    protected function loadOptionalCockpitIntegrationMigrations(): void
    {
        foreach ([
            'LBHurtado\\XJournal\\XJournalServiceProvider',
            'LBHurtado\\XFeedback\\XFeedbackServiceProvider',
            'LBHurtado\\XCampaign\\XCampaignServiceProvider',
        ] as $providerClass) {
            if (! class_exists($providerClass)) {
                continue;
            }

            $this->runMigrationFilesFromCandidates($this->packageMigrationPaths($providerClass));
        }
    }

    protected function loadSettlementEnvelopeMigrations(): void
    {
        $provider = 'LBHurtado\\SettlementEnvelope\\SettlementEnvelopeServiceProvider';

        if (! class_exists($provider)) {
            return;
        }

        $this->runMigrationFilesFromCandidates(
            $this->packageMigrationPaths($provider),
        );
    }

    protected function optionalProvider(string $providerClass): ?string
    {
        return class_exists($providerClass) ? $providerClass : null;
    }

    protected function runBaseWalletTablesMigrations(): void
    {
        if (Schema::hasTable('wallets')) {
            return;
        }

        $providers = [
            BavixWalletServiceProvider::class,
            LBHurtadoWalletServiceProvider::class,
        ];

        foreach ($providers as $providerClass) {
            $this->runMigrationFilesFromCandidates($this->packageMigrationPaths($providerClass));

            if (Schema::hasTable('wallets')) {
                return;
            }
        }

        throw new \RuntimeException('Wallet bootstrap failed: wallets table was not created.');
    }

    protected function runBaseVoucherTablesMigration(): void
    {
        if (Schema::hasTable('vouchers')) {
            return;
        }

        $packageRoot = $this->packageRoot(VouchersServiceProvider::class);

        $candidateFiles = [
            $packageRoot.'/publishes/migrations/2018_06_12_000000_create_voucher_tables.php',
            $packageRoot.'/database/migrations/2018_06_12_000000_create_voucher_tables.php',
        ];

        foreach ($candidateFiles as $file) {
            if (! is_file($file)) {
                continue;
            }

            $this->runMigrationFile($file);

            if (Schema::hasTable('vouchers')) {
                return;
            }
        }
    }

    protected function loadCashPackageMigrations(): void
    {
        $this->runMigrationFilesFromCandidates([
            $this->packageRoot(CashServiceProvider::class).'/database/migrations',
        ]);
    }

    protected function loadModelChannelPackageMigrations(): void
    {
        $this->runMigrationFilesFromCandidates([
            $this->packageRoot(ModelChannelServiceProvider::class).'/database/migrations',
        ]);
    }

    protected function loadVoucherPackageMigrations(): void
    {
        $this->runMigrationFilesFromCandidates([
            $this->packageRoot(VouchersServiceProvider::class).'/database/migrations',
        ]);
    }

    protected function runVoucherSupportMigrations(): void
    {
        $voucherRoot = $this->packageRoot(VoucherServiceProvider::class);
        $testMigrations = $voucherRoot.'/database/test-migrations';

        if (! is_dir($testMigrations)) {
            return;
        }

        $candidateFiles = [
            $testMigrations.'/2024_07_02_202500_create_money_issuers_table.php',
            $testMigrations.'/2024_08_03_202500_create_statuses_table.php',
            $testMigrations.'/2024_08_04_202500_create_tag_tables.php',
        ];

        foreach ($candidateFiles as $file) {
            if (! is_file($file)) {
                continue;
            }

            $this->runMigrationFile($file);
        }
    }

    /**
     * @param  array<int,string>  $paths
     */
    protected function runMigrationFilesFromCandidates(array $paths): void
    {
        foreach ($paths as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $files = glob($path.'/*.php') ?: [];
            sort($files);

            if ($files === []) {
                continue;
            }

            foreach ($files as $file) {
                if ($this->shouldSkipMigrationFile($file)) {
                    continue;
                }

                $this->runMigrationFile($file);
            }

            return;
        }
    }

    protected function runMigrationFile(string $file): void
    {
        if ($this->shouldSkipMigrationFile($file)) {
            return;
        }

        $instance = include $file;

        if (is_object($instance) && method_exists($instance, 'up')) {
            $instance->up();
        }
    }

    protected function shouldSkipMigrationFile(string $file): bool
    {
        $basename = basename($file);

        $skipPatterns = [
            'create_users_table',
            'create_password_reset_tokens_table',
            'create_password_resets_table',
            'create_sessions_table',
            'create_jobs_table',
            'create_cache_table',
        ];

        foreach ($skipPatterns as $pattern) {
            if (str_contains($basename, $pattern)) {
                return true;
            }
        }

        if ($basename === '2018_06_12_000000_create_voucher_tables.php' && Schema::hasTable('vouchers')) {
            return true;
        }

        return false;
    }

    /**
     * @return array<int,string>
     */
    protected function packageMigrationPaths(string $providerClass): array
    {
        $root = $this->packageRoot($providerClass);

        return [
            $root.'/database/migrations',
            $root.'/database',
            $root.'/publishes/migrations',
        ];
    }

    protected function packageRoot(string $providerClass): string
    {
        return dirname((new ReflectionClass($providerClass))->getFileName(), 2);
    }

    public function fakeAuditLogger(): FakeAuditLogger
    {
        return $this->fakeAuditLogger;
    }

    protected function seedInstructionItems(): void
    {
        $this->seed(InstructionItemSeeder::class);
    }

    protected function runMigrationDirectory(string $path): void
    {
        if (! is_dir($path)) {
            throw new \RuntimeException("Migration directory not found: {$path}");
        }

        $files = glob($path.'/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            $migration = include $file;

            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }
    }

    protected function loadContactPackageMigrations(): void
    {
        $this->runMigrationFilesFromCandidates([
            $this->packageRoot(ContactServiceProvider::class).'/database/migrations',
        ]);
    }

    protected function loadModelInputPackageMigrations(): void
    {
        $this->runMigrationFilesFromCandidates([
            $this->packageRoot(ModelInputServiceProvider::class).'/database/migrations',
        ]);
    }
}
