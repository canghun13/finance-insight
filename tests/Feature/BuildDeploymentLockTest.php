<?php

namespace Tests\Feature;

use App\Services\BuildDeploymentLock;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BuildDeploymentLockTest extends TestCase
{
    public function test_cleanup_requires_dry_run_and_respects_existing_deployment_lock(): void
    {
        $this->artisan('build:cleanup')->assertFailed();
        $old = storage_path();
        $dir = sys_get_temp_dir().'/build-lock-'.bin2hex(random_bytes(12));
        mkdir($dir.'/framework/cache', 0700, true);
        $this->app->useStoragePath($dir);
        $lock = app(BuildDeploymentLock::class);
        $handle = $lock->acquire();
        $this->assertNotFalse($handle);
        try { $this->artisan('build:cleanup', ['--dry-run' => true])->assertFailed(); }
        finally {
            if ($handle) $lock->release($handle);
            $this->app->useStoragePath($old);
            @unlink($dir.'/framework/cache/build-deployment.lock');
            rmdir($dir.'/framework/cache'); rmdir($dir.'/framework'); rmdir($dir);
        }
    }

    public function test_failed_transfer_releases_lock(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') $this->markTestSkipped('Linux flock semantics required.');
        $old = storage_path();
        $dir = sys_get_temp_dir().'/build-lock-'.bin2hex(random_bytes(12));
        mkdir($dir.'/framework/cache', 0700, true);
        $this->app->useStoragePath($dir);
        try {
            $process = new Process(['flock', '-n', $dir.'/framework/cache/build-deployment.lock', 'tar', '-xf', '-', '-C', $dir]);
            $process->setInput('invalid archive');
            $process->run();
            $this->assertFalse($process->isSuccessful());
            $lock = app(BuildDeploymentLock::class);
            $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            if ($handle) $lock->release($handle);
        } finally {
            $this->app->useStoragePath($old);
            @unlink($dir.'/framework/cache/build-deployment.lock');
            rmdir($dir.'/framework/cache'); rmdir($dir.'/framework'); rmdir($dir);
        }
    }

    public function test_flock_child_keeps_lock_after_launcher_is_killed(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') $this->markTestSkipped('Linux flock semantics required.');
        $old = storage_path();
        $dir = sys_get_temp_dir().'/build-lock-'.bin2hex(random_bytes(12));
        mkdir($dir.'/framework/cache', 0700, true);
        $this->app->useStoragePath($dir);
        $lock = app(BuildDeploymentLock::class);
        $process = new Process(['flock', '-n', $dir.'/framework/cache/build-deployment.lock', 'bash', '-c', 'echo READY; sleep 1; printf done > "$1"; sleep 3', '_', $dir.'/written']);
        try {
            $process->start();
            $until = microtime(true) + 10;
            while (! str_contains($process->getOutput(), "READY\n") && $process->isRunning() && microtime(true) < $until) usleep(10000);
            $this->assertStringContainsString("READY\n", $process->getOutput());
            $this->assertFalse($lock->acquire());
            $process->signal(9);
            usleep(100000);
            $this->assertFalse($lock->acquire());
            $handle = false;
            $until = microtime(true) + 10;
            while (! $handle && microtime(true) < $until) { usleep(100000); $handle = $lock->acquire(); }
            $this->assertNotFalse($handle);
            $this->assertSame('done', file_get_contents($dir.'/written'));
            if ($handle) $lock->release($handle);
            try { $process->wait(); } catch (ProcessSignaledException $exception) { /* Expected SIGKILL. */ }
        } finally {
            if ($process->isRunning()) $process->stop(0, 9);
            $this->app->useStoragePath($old);
            @unlink($dir.'/framework/cache/build-deployment.lock');
            @unlink($dir.'/written');
            rmdir($dir.'/framework/cache'); rmdir($dir.'/framework'); rmdir($dir);
        }
    }

    public function test_lock_excludes_other_holders_and_releases_on_process_death(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') $this->markTestSkipped('Linux flock semantics required.');
        $old = storage_path();
        $dir = sys_get_temp_dir().'/build-lock-'.bin2hex(random_bytes(12));
        mkdir($dir.'/framework/cache', 0700, true);
        $this->app->useStoragePath($dir);
        $lock = app(BuildDeploymentLock::class);
        $process = null;
        try {
            $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            $this->assertFalse($lock->acquire());
            $lock->release($handle);
            $code = '$f=fopen($argv[1],"c+e"); if (!$f || !flock($f,LOCK_EX|LOCK_NB)) exit(2); echo "ready\n"; flush(); sleep(30);';
            $process = new Process([PHP_BINARY, '-r', $code, $dir.'/framework/cache/build-deployment.lock']);
            $process->start();
            $until = microtime(true) + 10;
            while (! str_contains($process->getOutput(), "ready\n") && $process->isRunning() && microtime(true) < $until) usleep(10000);
            $this->assertStringContainsString("ready\n", $process->getOutput());
            $this->assertFalse($lock->acquire());
            $process->signal(9);
            try { $process->wait(); } catch (ProcessSignaledException $exception) { /* Expected SIGKILL. */ }
            $process = null;
            $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            $lock->release($handle);
        } finally {
            if ($process && $process->isRunning()) $process->stop(0, 9);
            $this->app->useStoragePath($old);
            @unlink($dir.'/framework/cache/build-deployment.lock');
            rmdir($dir.'/framework/cache'); rmdir($dir.'/framework'); rmdir($dir);
        }
    }
}
