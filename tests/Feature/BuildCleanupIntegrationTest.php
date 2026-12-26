<?php

namespace Tests\Feature;

use App\Services\BuildCleanupAudit;
use App\Services\BuildCleanupContext;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BuildCleanupIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_isolated_cleanup_recovers_interrupted_audit_and_deletes_only_eligible_asset(): void
    {
        $old = storage_path();
        $root = realpath(sys_get_temp_dir()).'/fi-cleanup-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        mkdir($root.'/storage/framework/cache', 0700, true);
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
            (new Process(['node', base_path('tests/Support/build-cleanup-fixture.mjs'), $root], base_path()))->mustRun();
            $oldAsset = $root.'/public/build/assets/a.js';
            $audit = app(BuildCleanupAudit::class);
            $interrupted = ['version' => 1, 'id' => str_repeat('a', 32), 'status' => 'running', 'attempts' => [['file' => 'assets/a.js', 'sha256' => hash_file('sha256', $oldAsset), 'state' => 'pending']], 'actual_reclaimed_bytes' => 0];
            $audit->write($interrupted);
            $this->artisan('build:cleanup', ['--dry-run' => true])->assertSuccessful();
            $this->assertFileExists($oldAsset);
            config()->set('financial_automation.max_memory_bytes', 1);
            $this->artisan('build:cleanup', ['--apply' => true])->assertFailed();
            $this->assertFileExists($oldAsset);
            config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
            config()->set('financial_automation.quota_report_max_age_seconds', 1);
            $this->app->instance(FinancialAutomationStorageGuard::class, new class extends FinancialAutomationStorageGuard {
                private int $checks = 0;
                public function check(?array $values = null): ?string {
                    if (++$this->checks === 2) sleep(2);
                    return parent::check($values);
                }
            });
            $this->artisan('build:cleanup', ['--apply' => true])->assertFailed();
            $this->assertFileExists($oldAsset);
            $this->app->forgetInstance(FinancialAutomationStorageGuard::class);
            config()->set('financial_automation.quota_report_max_age_seconds', 900);
            $this->artisan('build:cleanup', ['--apply' => true])->assertSuccessful();
            $this->assertFileDoesNotExist($oldAsset);
            $this->assertGreaterThanOrEqual(4, $report->calls);
            foreach (['b', 'c', 'd', 'e'] as $name) $this->assertFileExists($root.'/public/build/assets/'.$name.'.js');
            $auditPath = $root.'/storage/app/private/build-cleanup-results/'.str_repeat('a', 32).'.json';
            $record = json_decode(file_get_contents($auditPath), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('interrupted', $record['status']);
            $this->assertSame('retained_after_interruption', $record['attempts'][0]['state']);
            $this->artisan('build:cleanup', ['--apply' => true])->assertSuccessful();
        } finally {
            $this->app->useStoragePath($old);
            if (realpath($root) === $root && dirname($root) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'fi-cleanup-')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $item) $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                rmdir($root);
            }
        }
    }
}
