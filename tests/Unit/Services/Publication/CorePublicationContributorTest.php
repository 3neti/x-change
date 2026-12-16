<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use LBHurtado\XChange\Enums\PublicationInvocation;
use LBHurtado\XChange\Enums\PublicationOverwritePolicy;
use LBHurtado\XChange\Enums\PublicationScope;
use LBHurtado\XChange\Providers\XChangeServiceProvider;
use LBHurtado\XChange\Services\Publication\CorePublicationContributor;
use LBHurtado\XChange\Services\Publication\PublicationCatalog;

it('classifies the complete package publication inventory by ownership boundary', function (): void {
    $catalog = new PublicationCatalog([new CorePublicationContributor]);
    $build = $catalog->definitions(PublicationScope::Build);
    $install = $catalog->definitions(PublicationScope::Install);
    $advanced = $catalog->definitions(PublicationScope::Advanced);

    expect(array_column($build, 'id'))
        ->toContain(
            'x-change.ui',
            'x-cockpit.ui',
            'x-change.assets',
            'x-change.form-flow-driver',
            'x-change.form-flow-presentation',
            'x-change.link-preview-drivers',
            'x-change.envelope-driver',
            'form-flow.drivers',
            'form-flow.views',
            'form-handler.kyc.ui',
            'form-handler.location.ui',
            'form-handler.otp.ui',
            'form-handler.selfie.ui',
            'form-handler.signature.ui',
            'x-rider.drivers',
            'x-rider.ui',
            'x-ray.ui',
        )
        ->and(array_column($install, 'id'))
        ->toContain(
            'x-change.shell',
            'x-change.auth',
            'x-change.settings',
            'x-change.host-migrations',
            'x-change.legal',
            'onboarding.migrations',
        )
        ->and(array_column($advanced, 'id'))
        ->toContain(
            'x-change.config',
            'form-flow.config',
            'form-handler.otp.config',
            'x-rider.config',
            'x-ray.config',
            'onboarding.config',
        );
});

it('keeps build publication granular, generated, and safely replaceable', function (): void {
    $build = (new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build);

    expect($build)->not->toBeEmpty();

    foreach ($build as $definition) {
        expect($definition->invocation)->toBe(PublicationInvocation::Tag)
            ->and($definition->generated)->toBeTrue()
            ->and($definition->overwritePolicy)->toBe(PublicationOverwritePolicy::AlwaysGenerated)
            ->and($definition->verificationPaths)->not->toBeEmpty();
    }
});

it('publishes both voucher and campaign completion Form Flow drivers', function (): void {
    $build = (new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build);
    $definition = collect($build)->firstWhere('id', 'x-change.form-flow-driver');

    expect($definition?->verificationPaths ?? [])->toContain(
        config_path('form-flow-drivers/voucher-redemption.yaml'),
        config_path('form-flow-drivers/campaign-payment-completion.yaml'),
    );
});

it('publishes the guided claim presentation as a build input', function (): void {
    $build = (new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build);
    $definition = collect($build)->firstWhere('id', 'x-change.form-flow-presentation');

    expect($definition?->verificationPaths ?? [])->toContain(
        config_path('form-flow-presentations/guided-claim-v1.yaml'),
    );
});

it('publishes every packaged link-preview driver as a build input', function (): void {
    $build = (new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build);
    $definition = collect($build)->firstWhere('id', 'x-change.link-preview-drivers');
    $packagedDrivers = collect(glob(dirname(__DIR__, 4).'/config/link-preview-drivers/*.yaml'))
        ->map(fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();
    $publishedDrivers = collect($definition?->verificationPaths ?? [])
        ->map(fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($definition)->not->toBeNull()
        ->and($publishedDrivers)->toBe($packagedDrivers);
});

it('publishes the versioned experience registry and theme tokens as build inputs', function (): void {
    $build = (new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build);
    $definition = collect($build)->firstWhere('id', 'x-change.ui');

    expect($definition?->verificationPaths ?? [])->toContain(
        resource_path('js/experience/themes.ts'),
        resource_path('js/experience/themes.css'),
        resource_path('js/experience/claim-midnight.css'),
    );
});

it('keeps configuration overrides out of automatic build publication', function (): void {
    $catalog = new PublicationCatalog([new CorePublicationContributor]);
    $buildTargets = array_column($catalog->definitions(PublicationScope::Build), 'target');
    $advancedTargets = array_column($catalog->definitions(PublicationScope::Advanced), 'target');

    expect($buildTargets)
        ->not->toContain('x-change-config', 'form-flow-config', 'otp-handler-config', 'x-ray-config')
        ->and($advancedTargets)
        ->toContain('x-change-config', 'form-flow-config', 'otp-handler-config', 'x-ray-config');
});

it('publishes the legal agreement once as a host-owned install resource', function (): void {
    $definition = collect((new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Install))->firstWhere('id', 'x-change.legal');
    $paths = ServiceProvider::pathsToPublish(
        XChangeServiceProvider::class,
        'x-change-legal',
    );

    expect($definition)->not->toBeNull()
        ->and($definition->overwritePolicy)->toBe(PublicationOverwritePolicy::CreateIfMissing)
        ->and($paths)->toHaveKey(dirname(__DIR__, 4).'/resources/legal/EULA.md')
        ->and($paths[dirname(__DIR__, 4).'/resources/legal/EULA.md'])->toBe(base_path('EULA.md'));
});

it('leaves integration drivers with their owning packages rather than publishing host copies', function (): void {
    $definition = collect((new PublicationCatalog([new CorePublicationContributor]))
        ->definitions(PublicationScope::Build))->firstWhere('id', 'x-change.envelope-driver');

    expect($definition->verificationPaths)->toBe([config_path('envelope-drivers/account-funding-review.yaml')]);
    $paths = ServiceProvider::pathsToPublish(
        XChangeServiceProvider::class,
        'x-change-envelope-drivers',
    );
    expect(array_values($paths))->not->toContain(
        config_path('envelope-drivers/aui.personal-accident.provisional-cover.yaml'),
        config_path('envelope-drivers/philhealth.bst.demo.yaml'),
    );
});
