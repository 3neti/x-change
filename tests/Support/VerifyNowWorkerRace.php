<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

final class VerifyNowWorkerRace
{
    public static function prepare(): void
    {
        if (! function_exists('pcntl_fork')) {
            test()->markTestSkipped('The two-process worker race requires pcntl.');
        }

        $directory = sys_get_temp_dir().'/xchange-verify-race-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $parent = getmypid();
        register_shutdown_function(static function () use ($parent, $directory): void {
            if (getmypid() === $parent) {
                File::deleteDirectory($directory);
            }
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            $database = $directory.'/fixture.sqlite';
            DB::statement('VACUUM INTO ?', [$database]);
            config()->set('database.connections.testing.database', $database);
            DB::purge('testing');
        }
        config()->set([
            'cache.default' => 'file',
            'cache.stores.file.path' => $directory.'/cache',
            'cache.stores.file.lock_path' => $directory.'/locks',
            'x-change.funding.verification_lock_wait_seconds' => 0,
        ]);
        Cache::forgetDriver('file');
    }

    /** Run the HTTP request while the parent worker is inside its provider call. */
    public static function check(string $url): void
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork the manual verification fixture.');
        }
        if ($pid === 0) {
            try {
                DB::purge('testing');
                test()->postJson($url)->assertTooManyRequests()->assertHeader('Retry-After', '5');
                exit(0);
            } catch (Throwable $failure) {
                fwrite(STDERR, $failure->getMessage().PHP_EOL);
                exit(1);
            }
        }

        pcntl_waitpid($pid, $status);
        expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
    }
}
