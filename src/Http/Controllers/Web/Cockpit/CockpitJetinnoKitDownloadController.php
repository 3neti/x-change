<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Routing\Controller;
use LBHurtado\XApiJetinno\JetinnoServiceProvider;
use ReflectionClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class CockpitJetinnoKitDownloadController extends Controller
{
    public function __invoke(string $file): BinaryFileResponse
    {
        $path = self::path($file);
        abort_unless($path !== null, 404);

        return response()->download($path, basename($path), ['Cache-Control' => 'private, no-store']);
    }

    public static function path(string $file): ?string
    {
        $files = [
            'collection' => 'jetinno-a5.postman_collection.json',
            'environment' => 'jetinno-local.postman_environment.json',
            'guide' => 'README.md',
            'license' => 'QR-CODE-LICENSE.txt',
        ];

        if (! isset($files[$file]) || ! class_exists(JetinnoServiceProvider::class)) {
            return null;
        }

        $provider = (new ReflectionClass(JetinnoServiceProvider::class))->getFileName();
        if (! is_string($provider)) {
            return null;
        }
        $path = dirname($provider, 2).'/postman/'.$files[$file];

        return is_file($path) ? $path : null;
    }
}
