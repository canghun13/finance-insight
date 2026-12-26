<?php

namespace Tests\Feature;

use App\Services\BuildCleanupContext;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BuildCleanupReportExpiryTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_report_stops_cleanup_before_deleting_and_releases_locks(): void
    {
        $oldStorage = storage_path();
        $root = realpath(sys_get_temp_dir()).'/fi-cleanup-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        mkdir($root.'/storage/framework/cache', 0700, true);
        $this->app->useStoragePath($root.'/storage');
        $this->app->instance(BuildCleanupContext::class, new class($root) extends BuildCleanupContext {
            public function __construct(private string $root) {}
            public function project(): string { return $this->root; }
        });
        foreach (['quota_report_path' => $root.'/quota.json', 'quota_report_max_age_seconds' => 1, 'quota_limit_bytes' => 1000000000, 'quota_correction_bytes' => 0, 'quota_mysql_connection' => 'mysql', 'quota_mysql_databases' => 'fixture', 'min_quota_free_bytes' => 1, 'min_filesystem_free_bytes' => 1, 'max_database_bytes' => PHP_INT_MAX, 'max_memory_bytes' => PHP_INT_MAX] as $key => $value) config()->set('financial_automation.'.$key, $value);
        $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        $guard = new class extends FinancialAutomationStorageGuard {
            public array $results = [];
            public function check(?array $values = null): ?string {
                if (count($this->results) === 1) sleep(2);
                return $this->results[] = parent::check($values);
            }
        };
        $this->app->instance(FinancialAutomationStorageGuard::class, $guard);
        try {
            (new Process(['node', base_path('tests/Support/build-cleanup-fixture.mjs'), $root], base_path()))->mustRun();
            $oldAsset = $root.'/public/build/assets/a.js';
            $originalHash = hash_file('sha256', $oldAsset);
            $this->artisan('build:cleanup', ['--apply' => true])->assertFailed();
            $this->assertContains('quota_unknown', $guard->results);
            $this->assertSame($originalHash, hash_file('sha256', $oldAsset));
            foreach ([$root.'/storage/framework/cache/build-deployment.lock', $root.'/quota.json.lock'] as $path) {
                $handle = fopen($path, 'c');
                $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
                flock($handle, LOCK_UN); fclose($handle);
            }
        } finally {
            $this->app->useStoragePath($oldStorage);
            if (realpath($root) === $root && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'fi-cleanup-')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $item) $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                rmdir($root);
            }
        }
    }
}
