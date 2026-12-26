<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationLock;
use Tests\TestCase;

class CompressDevelopmentBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_runs_worker_and_recovers_after_original_is_removed(): void
    {
        $oldHome = getenv('HOME');
        $home = sys_get_temp_dir().'/backup-command-'.bin2hex(random_bytes(12));
        $directory = $home.'/finance-insight-db-backups';
        mkdir($directory, 0700, true);
        $path = $directory.'/financial-export.json';
        file_put_contents($path, 'isolated fixture');
        putenv('HOME='.$home);
        $report = $home.'/quota.json';
        config()->set('financial_automation.quota_report_path', $report);
        config()->set('financial_automation.quota_report_max_age_seconds', 900);
        config()->set('financial_automation.quota_limit_bytes', 1000000000);
        config()->set('financial_automation.quota_correction_bytes', 0);
        config()->set('financial_automation.quota_mysql_connection', 'mysql');
        config()->set('financial_automation.quota_mysql_databases', 'fixture');
        config()->set('financial_automation.min_quota_free_bytes', 1);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
        $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        try {
            $lock = app(FinancialAutomationLock::class);
            $handle = $lock->acquire();
            $this->assertNotFalse($handle);
            try { $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed(); }
            finally { $lock->release($handle); }
            $this->assertFileExists($path);
            $leaseLock = fopen($report.'.lock', 'c');
            $this->assertTrue(flock($leaseLock, LOCK_EX | LOCK_NB));
            try { $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed(); }
            finally { flock($leaseLock, LOCK_UN); fclose($leaseLock); }
            $this->assertFileExists($path);
            config()->set('financial_automation.max_memory_bytes', 1);
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed();
            $this->assertFileExists($path);
            config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
            config()->set('financial_automation.quota_report_max_age_seconds', 1);
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed();
            $this->assertFileExists($path);
            config()->set('financial_automation.quota_report_max_age_seconds', 900);
            $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
                protected function runWorker(int $timeout): array { throw new \RuntimeException('measurement_failed'); }
            });
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed();
            $this->assertFileExists($path);
            $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
                protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
            });
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertSuccessful();
            $this->assertFileDoesNotExist($path);
            $this->assertSame('isolated fixture', gzdecode(file_get_contents($path.'.gz')));
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertSuccessful();
            file_put_contents($path.'.gz', gzencode('different'));
            $this->artisan('storage:compress-backup', ['target' => 'shared-financial-export'])->assertFailed();
        } finally {
            $oldHome === false ? putenv('HOME') : putenv('HOME='.$oldHome);
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            rmdir($home);
        }
    }
    public function test_invalid_and_missing_paths_are_rejected_before_work(): void
    {
        Http::preventStrayRequests();
        $this->artisan('storage:compress-backup', ['target' => '../production.sqlite'])->assertFailed();
        $this->artisan('storage:compress-backup', ['target' => 'missing-backup.sql'])->assertFailed();
    }
}
