<?php

declare(strict_types=1);

it('does not bind runtime code to concrete host application models', function (): void {
    $packageRoot = dirname(__DIR__, 3);
    $runtimeFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $packageRoot.'/src',
        FilesystemIterator::SKIP_DOTS,
    ));

    foreach ($runtimeFiles as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = file_get_contents($file->getPathname());

        expect($source)
            ->not->toMatch('/^use App\\\\/m')
            ->not->toMatch('/\\\\App\\\\Models\\\\[A-Za-z0-9_]+::class/');
    }

    foreach (glob($packageRoot.'/config/*.php') ?: [] as $path) {
        $source = file_get_contents($path);

        expect($source)
            ->not->toMatch('/^use App\\\\/m')
            ->not->toMatch('/\\\\App\\\\Models\\\\[A-Za-z0-9_]+::class/');
    }
});

it('declares external repositories and permits only reviewed Cockpit prerelease pins', function (): void {
    $composer = json_decode(
        file_get_contents(dirname(__DIR__, 3).'/composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    foreach ($composer['repositories'] ?? [] as $repository) {
        expect($repository)
            ->toHaveKey('type', 'git')
            ->not->toHaveKey('options');
    }

    // Remove these review-only pins once both Cockpit packages have approved releases.
    $cockpitReviewPins = [
        '3neti/x-cockpit' => 'ef7a17e8a1dc72d91f5b438253c092409696e6be',
        '3neti/x-cockpit-default' => '72a1f540a289dcadd9f6c27217558ca6cd70f852',
    ];
    $locked = array_column(json_decode(
        file_get_contents(dirname(__DIR__, 3).'/composer.lock'),
        true,
        flags: JSON_THROW_ON_ERROR,
    )['packages'], null, 'name');

    foreach ($composer['require'] ?? [] as $package => $constraint) {
        if (! str_starts_with($package, '3neti/')) {
            continue;
        }

        if (isset($cockpitReviewPins[$package]) && str_contains($constraint, 'dev-')) {
            expect($constraint)->toBe('dev-codex/cockpit-scaffold as 0.1.0')
                ->and($locked[$package]['source']['url'])->toBe("https://github.com/{$package}.git")
                ->and($locked[$package]['source']['reference'])->toBe($cockpitReviewPins[$package])
                ->and($locked[$package]['dist']['reference'])->toBe($cockpitReviewPins[$package]);

            continue;
        }

        expect($constraint)->not->toContain('dev-');
    }
});
