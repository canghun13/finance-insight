<?php

namespace Tests\Feature;

use App\Services\BuildDeploymentLock;
use App\Services\BuildCleanupContext;
use App\Services\FinancialAccountStorageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ComposerCacheInspectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_composer_install_holds_project_lock_against_cleanup(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') $this->markTestSkipped('Server Composer and flock required.');
        $old = storage_path();
        $root = realpath(sys_get_temp_dir()).'/composer-install-'.bin2hex(random_bytes(12));
        mkdir($root.'/storage/framework/cache/composer-downloads', 0700, true);
        mkdir($root.'/composer-home', 0700);
        file_put_contents($root.'/hold.php', '<?php file_put_contents("running", "ready"); sleep(8);');
        file_put_contents($root.'/composer.json', json_encode(['name' => 'fixture/cache', 'scripts' => ['pre-install-cmd' => '@php hold.php']], JSON_THROW_ON_ERROR));
        $this->app->useStoragePath($root.'/storage');
        $environment = ['COMPOSER_HOME' => $root.'/composer-home', 'COMPOSER_CACHE_DIR' => $root.'/storage/framework/cache/composer-downloads', 'COMPOSER_DISABLE_NETWORK' => '1'];
        $process = new \Symfony\Component\Process\Process(['flock', '-n', $root.'/storage/framework/cache/build-deployment.lock', 'composer', 'install', '--no-interaction', '--no-plugins', '--no-progress'], $root,
            $environment);
        try {
            $prepare = new \Symfony\Component\Process\Process(['composer', 'update', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction', '--no-progress'], $root, $environment);
            $prepare->run();
            $this->assertTrue($prepare->isSuccessful(), 'Cannot create the isolated offline lock file.');
            $process->start();
            $until = microtime(true) + 15;
            while (! file_exists($root.'/running') && $process->isRunning() && microtime(true) < $until) usleep(10000);
            $this->assertFileExists($root.'/running');
            $this->artisan('storage:composer-cache', ['--apply' => true])->assertFailed();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), 'Isolated Composer install failed.');
            $lock = app(BuildDeploymentLock::class); $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            if ($handle) $lock->release($handle);
        } finally {
            if ($process->isRunning()) $process->stop(0, 9);
            $this->app->useStoragePath($old);
            if (realpath($root) === $root && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'composer-install-')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $item) $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                rmdir($root);
            }
        }
    }

    public function test_dedicated_cache_clear_is_isolated_and_repeatable(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') $this->markTestSkipped('Server Composer and flock required.');
        $old = storage_path();
        $root = realpath(sys_get_temp_dir()).'/composer-inspection-'.bin2hex(random_bytes(12));
        mkdir($root.'/storage/framework/cache/composer-downloads/files/example', 0700, true);
        mkdir($root.'/storage/app/private', 0700, true);
        mkdir($root.'/vendor', 0700);
        $composerContent = '{"name":"fixture/cache"}';
        file_put_contents($root.'/composer.json', $composerContent);
        $lockContent = '{"packages":[],"packages-dev":[]}';
        file_put_contents($root.'/composer.lock', $lockContent);
        file_put_contents($root.'/vendor/sentinel', 'vendor sentinel');
        $cached = $root.'/storage/framework/cache/composer-downloads/files/example/test.zip';
        file_put_contents($cached, random_bytes(65536));
        $this->app->useStoragePath($root.'/storage');
        $this->app->instance(BuildCleanupContext::class, new class($root) extends BuildCleanupContext {
            public function __construct(private string $root) {}
            public function project(): string { return $this->root; }
        });
        foreach (['quota_report_path' => $root.'/quota.json', 'quota_report_max_age_seconds' => 900, 'quota_limit_bytes' => 1000000000, 'quota_correction_bytes' => 0, 'quota_mysql_connection' => 'mysql', 'quota_mysql_databases' => 'fixture', 'min_quota_free_bytes' => 1, 'min_filesystem_free_bytes' => 1, 'max_database_bytes' => PHP_INT_MAX, 'max_memory_bytes' => PHP_INT_MAX] as $key => $value) config()->set('financial_automation.'.$key, $value);
        $report = new class extends FinancialAccountStorageReport {
            public int $calls = 0;
            protected function runWorker(int $timeout): array { $this->calls++; return ['home_bytes' => 80, 'database_bytes' => 10]; }
        };
        $this->app->instance(FinancialAccountStorageReport::class, $report);
        try {
            $status = Artisan::call('storage:composer-cache', ['--dry-run' => true]);
            $this->assertSame(0, $status, Artisan::output());
            $this->assertFileExists($cached);
            $lock = app(BuildDeploymentLock::class); $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            try { $this->artisan('storage:composer-cache', ['--apply' => true])->assertFailed(); }
            finally { $lock->release($handle); }
            $this->assertFileExists($cached);
            config()->set('financial_automation.max_memory_bytes', 1);
            $this->artisan('storage:composer-cache', ['--apply' => true])->assertFailed();
            $this->assertFileExists($cached);
            config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
            file_put_contents($root.'/composer.json', json_encode(['name' => 'fixture/cache', 'config' => ['cache-files-dir' => $root.'/outside']], JSON_THROW_ON_ERROR));
            $this->artisan('storage:composer-cache', ['--apply' => true])->assertFailed();
            $this->assertFileExists($cached);
            file_put_contents($root.'/composer.json', $composerContent);
            $status = Artisan::call('storage:composer-cache', ['--apply' => true]);
            $output = Artisan::output();
            $this->assertSame(0, $status, $output);
            $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $this->assertGreaterThan(0, $result['reclaimed_bytes']);
            $recordPath = $root.'/storage/app/private/build-cleanup-results/'.$result['run_id'].'.json';
            $record = json_decode(file_get_contents($recordPath), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('completed', $record['status']);
            $this->assertSame($result['reclaimed_bytes'], $record['actual_reclaimed_bytes']);
            $this->assertFileDoesNotExist($cached);
            $this->assertSame($lockContent, file_get_contents($root.'/composer.lock'));
            $this->assertSame('vendor sentinel', file_get_contents($root.'/vendor/sentinel'));
            $this->assertGreaterThanOrEqual(3, $report->calls);
            $this->artisan('storage:composer-cache', ['--apply' => true])->assertSuccessful();
        } finally {
            $this->app->useStoragePath($old);
            if (realpath($root) === $root && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'composer-inspection-')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $item) $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                rmdir($root);
            }
        }
    }

    public function test_explicit_mode_is_required_and_inspection_respects_build_lock(): void
    {
        $this->artisan('storage:composer-cache')->assertFailed();
        $old = storage_path();
        $dir = sys_get_temp_dir().'/composer-inspection-'.bin2hex(random_bytes(12));
        mkdir($dir.'/framework/cache', 0700, true);
        $this->app->useStoragePath($dir);
        $lock = app(BuildDeploymentLock::class);
        $handle = $lock->acquire();
        $this->assertNotFalse($handle);
        try { $this->artisan('storage:composer-cache', ['--dry-run' => true])->assertFailed(); }
        finally {
            if ($handle) $lock->release($handle);
            $this->app->useStoragePath($old);
            @unlink($dir.'/framework/cache/build-deployment.lock');
            rmdir($dir.'/framework/cache'); rmdir($dir.'/framework'); rmdir($dir);
        }
    }
}
